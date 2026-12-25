<?php

declare(strict_types=1);

namespace Maidemde\TypovigilAgent\Service;

use Psr\Log\LoggerInterface;
use TYPO3\CMS\Core\Http\RequestFactory;
use TYPO3\CMS\Core\Registry;

/**
 * Sends the package list to the hub.
 *
 * The instance pushes; the hub never reaches in here. That way a monitored site
 * needs no publicly reachable endpoint of its own.
 */
final readonly class ReportSender
{
    private const REGISTRY_NAMESPACE = 'typovigil_agent';
    private const REGISTRY_KEY = 'lastReportHash';
    private const TIMEOUT = 15;
    /** The change listener runs inside extension:setup, so a slow hub must not hold it up. */
    public const LISTENER_TIMEOUT = 5;

    public function __construct(
        private PackageCollector $collector,
        private RequestFactory $requestFactory,
        private Registry $registry,
        private LoggerInterface $logger,
        private HubConnection $connection,
    ) {}

    /**
     * @param bool $onlyOnChange Skip the request when nothing changed since last time
     * @param int $timeout Seconds to wait for the hub
     * @return bool true when the hub accepted the report, or when there was nothing to send
     */
    public function send(bool $onlyOnChange = false, int $timeout = self::TIMEOUT): bool
    {
        return $this->attempt($onlyOnChange, $timeout) === null;
    }

    /**
     * Like send(), but says what went wrong.
     *
     * @param array{0: string, 1: string}|null $connection Hub URL and token to use instead of the configured ones
     * @return string|null null when the hub accepted the report, or when there was nothing to send
     */
    public function attempt(bool $onlyOnChange = false, int $timeout = self::TIMEOUT, ?array $connection = null): ?string
    {
        $connection ??= $this->connection->resolve();
        if ($connection === null) {
            $this->logger->warning('TypoVigil agent: hubUrl or token not configured, skipping report');

            return 'Not connected to a hub yet. Run "typovigil-agent:connect" or set TYPOVIGIL_AGENT_HUB_URL and TYPOVIGIL_AGENT_TOKEN.';
        }

        [$hubUrl, $token] = $connection;

        // Refuse to send a bearer token over plain http — it would travel readable.
        if (!self::isSecureHubUrl($hubUrl)) {
            $this->logger->error('TypoVigil agent: hubUrl must use https', ['hubUrl' => $hubUrl]);

            return 'The hub URL must start with https://.';
        }

        // A failing collector must not take a scheduler run or a deploy down with it.
        try {
            $body = json_encode($this->collector->collect(), JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger->error('TypoVigil agent: could not build the report', ['exception' => $e->getMessage()]);

            return 'The report could not be built: ' . $e->getMessage();
        }

        $hash = hash('sha256', $body);

        if ($onlyOnChange && $this->registry->get(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY) === $hash) {
            return null;
        }

        try {
            $response = $this->requestFactory->request(
                rtrim($hubUrl, '/') . '/typovigil/report',
                'POST',
                [
                    'timeout' => $timeout,
                    // Answers of 400 and above are handled below, with a message per status.
                    'http_errors' => false,
                    // The bearer token must never follow a redirect somewhere else.
                    'allow_redirects' => false,
                    'headers' => [
                        'Authorization' => 'Bearer ' . $token,
                        'Content-Type' => 'application/json',
                    ],
                    'body' => $body,
                ]
            );
        } catch (\Throwable $e) {
            $this->logger->error('TypoVigil agent: report failed', ['exception' => $e->getMessage()]);

            return 'The hub could not be reached: ' . $e->getMessage();
        }

        $status = $response->getStatusCode();
        // 204 is what the hub answers. Any other 2xx is some other page that happens to exist there.
        if ($status !== 204) {
            $this->logger->error('TypoVigil agent: hub rejected the report', ['status' => $status]);

            return match (true) {
                $status === 401 => 'The hub does not know this token (401). Issue a new one in the hub and try again.',
                $status === 429 => 'The hub refuses further attempts for now (429). Wait a minute and try again.',
                $status >= 300 && $status < 400 => sprintf(
                    'The hub URL redirects to %s (%d). Use the final address.',
                    $response->getHeaderLine('Location'),
                    $status
                ),
                default => sprintf('There is no TypoVigil hub at this URL, or it is broken (status %d).', $status),
            };
        }

        // Only remember the hash after the hub confirmed, so a failed send is retried.
        $this->registry->set(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY, $hash);

        return null;
    }

    public static function isSecureHubUrl(string $hubUrl): bool
    {
        if (str_starts_with($hubUrl, 'https://')) {
            return true;
        }

        $host = parse_url($hubUrl, PHP_URL_HOST);

        return str_starts_with($hubUrl, 'http://') && ($host === 'localhost' || $host === '127.0.0.1');
    }
}
