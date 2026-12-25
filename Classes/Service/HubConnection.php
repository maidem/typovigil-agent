<?php

declare(strict_types=1);

namespace Maidemde\TypovigilAgent\Service;

use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Registry;

/**
 * Where to report to, and with which token.
 *
 * The environment wins. Without it the connection stored by
 * `typovigil-agent:connect` is used. That one lives in the database rather
 * than in config/system, because config/system is rebuilt from the image on
 * every container deploy while the database survives it.
 */
final readonly class HubConnection
{
    private const REGISTRY_NAMESPACE = 'typovigil_agent';
    private const REGISTRY_KEY = 'connection';

    public function __construct(private Registry $registry) {}

    public function isSetByEnvironment(): bool
    {
        return $this->fromEnvironment() !== null;
    }

    /**
     * @return array{0: string, 1: string}|null hub URL and token
     */
    public function resolve(): ?array
    {
        return $this->fromEnvironment() ?? $this->fromRegistry();
    }

    public function store(string $hubUrl, string $token): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            json_encode([$hubUrl, $token], JSON_THROW_ON_ERROR),
            $this->context(),
            $nonce,
            $this->key()
        );

        $this->registry->set(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY, base64_encode($nonce . $cipher));
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function fromEnvironment(): ?array
    {
        $hubUrl = trim((string)getenv('TYPOVIGIL_AGENT_HUB_URL'));
        $token = trim((string)getenv('TYPOVIGIL_AGENT_TOKEN'));

        return $hubUrl === '' || $token === '' ? null : [$hubUrl, $token];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private function fromRegistry(): ?array
    {
        $raw = base64_decode((string)$this->registry->get(self::REGISTRY_NAMESPACE, self::REGISTRY_KEY, ''), true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
            return null;
        }

        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
            $this->context(),
            substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES),
            $this->key()
        );
        $connection = $plain === false ? null : json_decode($plain, true);

        return is_array($connection) && isset($connection[0], $connection[1])
            ? [(string)$connection[0], (string)$connection[1]]
            : null;
    }

    /**
     * Ties the stored connection to the application context. A production
     * database copied to a development machine must not start reporting that
     * machine's versions under the live project. Main context only, since web
     * and CLI may differ in the sub-context.
     */
    private function context(): string
    {
        return explode('/', (string)Environment::getContext())[0];
    }

    private function key(): string
    {
        return hash('sha256', 'typovigil_agent' . ($GLOBALS['TYPO3_CONF_VARS']['SYS']['encryptionKey'] ?? ''), true);
    }
}
