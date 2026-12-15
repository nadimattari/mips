<?php

declare(strict_types=1);

namespace nadimattari\mips;

use InvalidArgumentException;
use JsonException;

/**
 * MIPS e-commerce integration
 */
class Mips
{
    private const URL_LOAD_PAYMENT_ZONE = 'https://api.mips.mu/api/load_payment_zone';
    private const URL_DECRYPT_IMN_DATA  = 'https://api.mips.mu/api/decrypt_imn_data';

    private const DEFAULT_USER_AGENT      = 'nadimattari-mips-php/1.0';
    private const DEFAULT_CONNECT_TIMEOUT = 10;
    private const DEFAULT_TIMEOUT         = 30;

    private array  $payload         = [];
    private string $user_agent      = self::DEFAULT_USER_AGENT;
    private int    $connect_timeout = self::DEFAULT_CONNECT_TIMEOUT;
    private int    $timeout         = self::DEFAULT_TIMEOUT;

    private string $id_merchant     = '';
    private string $id_entity       = '';
    private string $operator        = '';
    private string $operator_pass   = '';
    private string $salt            = '';
    private string $cipher_key      = '';
    private string $basic_auth_user = '';
    private string $basic_auth_pass = '';

    /** @var callable|null */
    private $httpClient = null;

    /**
     * @param array<string, mixed> $params
     * @param callable|null        $httpClient Optional transport for testing:
     * fn(string $url, array $headers, string $body, array $options): array{status: int, body: string}
     */
    public function __construct(array $params = [], ?callable $httpClient = null)
    {
        $this->httpClient = $httpClient;

        if (isset($params['id_merchant'])) {
            $this->setIdMerchant((string) $params['id_merchant']);
        }
        if (isset($params['id_entity'])) {
            $this->setIdEntity((string) $params['id_entity']);
        }
        if (isset($params['operator'])) {
            $this->setOperator((string) $params['operator']);
        }
        if (isset($params['operator_pass'])) {
            $this->setOperatorPass((string) $params['operator_pass']);
        }
        if (isset($params['salt'])) {
            $this->setSalt((string) $params['salt']);
        }
        if (isset($params['cipher_key'])) {
            $this->setCipherKey((string) $params['cipher_key']);
        }
        if (isset($params['basic_auth_user'])) {
            $this->setBasicAuthUser((string) $params['basic_auth_user']);
        }
        if (isset($params['basic_auth_pass'])) {
            $this->setBasicAuthPass((string) $params['basic_auth_pass']);
        }
        if (isset($params['user_agent'])) {
            $this->setUserAgent((string) $params['user_agent']);
        }
        if (isset($params['connect_timeout'])) {
            $this->setConnectTimeout((int) $params['connect_timeout']);
        }
        if (isset($params['timeout'])) {
            $this->setTimeout((int) $params['timeout']);
        }
    }

    /**
     * Redact sensitive credentials in debug dumps.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'payload'         => $this->payload,
            'user_agent'      => $this->user_agent,
            'connect_timeout' => $this->connect_timeout,
            'timeout'         => $this->timeout,
            'id_merchant'     => $this->id_merchant,
            'id_entity'       => $this->id_entity,
            'operator'        => $this->operator,
            'operator_pass'   => $this->operator_pass   !== '' ? '***REDACTED***' : '',
            'salt'            => $this->salt            !== '' ? '***REDACTED***' : '',
            'cipher_key'      => $this->cipher_key      !== '' ? '***REDACTED***' : '',
            'basic_auth_pass' => $this->basic_auth_pass !== '' ? '***REDACTED***' : '',
            'basic_auth_user' => $this->basic_auth_user,
        ];
    }

    /**
     * @param string $url
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws MipsException
     */
    private function request(string $url, array $payload): array
    {
        $payload['authentify'] = [
            'id_merchant'       => $this->getIdMerchant(),
            'id_entity'         => $this->getIdEntity(),
            'id_operator'       => $this->getOperator(),
            'operator_password' => $this->getOperatorPass(),
        ];

        try {
            $jsonBody = json_encode($payload, JSON_THROW_ON_ERROR);
        } 
        catch (JsonException $e) {
            throw new MipsException('Failed to encode MIPS request payload as JSON: ' . $e->getMessage(), 0, $e);
        }

        $headers = [
            'Authorization: Basic ' . base64_encode($this->getBasicAuthUser() . ':' . $this->getBasicAuthPass()),
            'Content-Type: application/json',
            'Accept: application/json',
            'Cache-Control: no-cache',
        ];

        $options = [
            'user_agent'      => $this->getUserAgent(),
            'connect_timeout' => $this->getConnectTimeout(),
            'timeout'         => $this->getTimeout(),
        ];

        $response = $this->httpClient !== null
            ? ($this->httpClient)($url, $headers, $jsonBody, $options)
            : $this->executeCurl($url, $headers, $jsonBody, $options);

        $statusCode = (int) ($response['status'] ?? 0);
        $rawBody    = (string) ($response['body'] ?? '');

        if ($statusCode < 200 || $statusCode >= 300) {
            throw new MipsException(
                sprintf('MIPS API request failed with HTTP status %d.', $statusCode),
                $statusCode,
                null,
                $statusCode,
                $rawBody
            );
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new MipsException(
                'Failed to decode MIPS API response as JSON: ' . $e->getMessage(),
                0,
                $e,
                $statusCode,
                $rawBody
            );
        }

        if (!is_array($decoded)) {
            throw new MipsException(
                'Unexpected non-object JSON response from MIPS API.',
                0,
                null,
                $statusCode,
                $rawBody
            );
        }

        return $decoded;
    }

    /**
     * @param string $url
     * @param array<int, string> $headers
     * @param string $jsonBody
     * @param array{user_agent: string, connect_timeout: int, timeout: int} $options
     * @return array{status: int, body: string}
     * @throws MipsException
     */
    private function executeCurl(string $url, array $headers, string $jsonBody, array $options): array
    {
        $curl = curl_init();
        if ($curl === false) {
            throw new MipsException('Failed to initialize cURL session.');
        }

        try {
            curl_setopt_array($curl, [
                CURLOPT_URL             => $url,
                CURLOPT_USERAGENT       => $options['user_agent'],
                CURLOPT_RETURNTRANSFER  => true,
                CURLOPT_FOLLOWLOCATION  => false,
                CURLOPT_MAXREDIRS       => 0,
                CURLOPT_PROTOCOLS       => CURLPROTO_HTTPS,
                CURLOPT_FORBID_REUSE    => true,
                CURLOPT_FRESH_CONNECT   => true,
                CURLOPT_VERBOSE         => false,
                CURLOPT_SSL_VERIFYPEER  => true,
                CURLOPT_SSL_VERIFYHOST  => 2,
                CURLOPT_CONNECTTIMEOUT  => $options['connect_timeout'],
                CURLOPT_TIMEOUT         => $options['timeout'],
                CURLOPT_POST            => true,
                CURLOPT_POSTFIELDS      => $jsonBody,
                CURLOPT_HTTPHEADER      => $headers,
            ]);

            $resp = curl_exec($curl);
            if ($resp === false) {
                $errno = curl_errno($curl);
                $error = curl_error($curl);
                throw new MipsException(
                    sprintf('cURL request to MIPS API failed (%d): %s', $errno, $error),
                    $errno
                );
            }

            $statusCode = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);

            return [
                'status' => $statusCode,
                'body'   => (string) $resp,
            ];
        } 
        finally {
            if (is_resource($curl)) {
                curl_close($curl);
            }
        }
    }

    /**
     * @return array<string, mixed>
     * @throws MipsException
     * @see https://docs.mips.mu/docs/merchant-api/a4cae076c9b7e-load-payment-zone
     */
    public function loadPaymentZone(): array
    {
        $payload = $this->getPayload();
        $payload['request_mode'] ??= 'simple';
        $payload['touchpoint']   ??= 'web';

        return $this->request(self::URL_LOAD_PAYMENT_ZONE, $payload);
    }

    /**
     * @param string|null $cryptedData Optional received_crypted_data from the IMN callback
     * @return array<string, mixed>
     * @throws MipsException
     * @see https://docs.mips.mu/docs/merchant-api/59cb694472f24-decrypt-imn-callback-data
     */
    public function decryptImnData(?string $cryptedData = null): array
    {
        $payload = $this->getPayload();
        $payload['salt']       ??= $this->getSalt();
        $payload['cipher_key'] ??= $this->getCipherKey();

        if ($cryptedData !== null) {
            $payload['received_crypted_data'] = $cryptedData;
        }

        return $this->request(self::URL_DECRYPT_IMN_DATA, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return self
     */
    public function setPayload(array $payload): self
    {
        $this->payload = $payload;
        return $this;
    }

    public function getUserAgent(): string
    {
        return $this->user_agent;
    }

    public function setUserAgent(string $user_agent): self
    {
        $this->user_agent = $user_agent;
        return $this;
    }

    public function getConnectTimeout(): int
    {
        return $this->connect_timeout;
    }

    public function setConnectTimeout(int $seconds): self
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('Connect timeout must be at least 1 second.');
        }

        $this->connect_timeout = $seconds;
        return $this;
    }

    public function getTimeout(): int
    {
        return $this->timeout;
    }

    public function setTimeout(int $seconds): self
    {
        if ($seconds < 1) {
            throw new InvalidArgumentException('Timeout must be at least 1 second.');
        }

        $this->timeout = $seconds;
        return $this;
    }

    public function getIdMerchant(): string
    {
        return $this->id_merchant;
    }

    public function setIdMerchant(string $id_merchant): self
    {
        $this->id_merchant = $id_merchant;
        return $this;
    }

    public function getIdEntity(): string
    {
        return $this->id_entity;
    }

    public function setIdEntity(string $id_entity): self
    {
        $this->id_entity = $id_entity;
        return $this;
    }

    public function getOperator(): string
    {
        return $this->operator;
    }

    public function setOperator(string $operator): self
    {
        $this->operator = $operator;
        return $this;
    }

    public function getOperatorPass(): string
    {
        return $this->operator_pass;
    }

    public function setOperatorPass(string $operator_pass): self
    {
        $this->operator_pass = $operator_pass;
        return $this;
    }

    public function getSalt(): string
    {
        return $this->salt;
    }

    public function setSalt(string $salt): self
    {
        $this->salt = $salt;
        return $this;
    }

    public function getCipherKey(): string
    {
        return $this->cipher_key;
    }

    public function setCipherKey(string $cipher_key): self
    {
        $this->cipher_key = $cipher_key;
        return $this;
    }

    public function getBasicAuthUser(): string
    {
        return $this->basic_auth_user;
    }

    public function setBasicAuthUser(string $basic_auth_user): self
    {
        $this->basic_auth_user = $basic_auth_user;
        return $this;
    }

    public function getBasicAuthPass(): string
    {
        return $this->basic_auth_pass;
    }

    public function setBasicAuthPass(string $basic_auth_pass): self
    {
        $this->basic_auth_pass = $basic_auth_pass;
        return $this;
    }
}
