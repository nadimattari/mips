<?php

declare(strict_types=1);

namespace nadimattari\mips\Tests;

use InvalidArgumentException;
use JsonException;
use nadimattari\mips\Mips;
use nadimattari\mips\MipsException;
use PHPUnit\Framework\TestCase;

class MipsTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function defaultConfig(): array
    {
        return [
            'id_merchant'     => 'merchant-123',
            'id_entity'       => 'entity-456',
            'operator'        => 'operator-789',
            'operator_pass'   => 'op-secret',
            'salt'            => 'salt-secret',
            'cipher_key'      => 'cipher-secret',
            'basic_auth_user' => 'basic-user',
            'basic_auth_pass' => 'basic-pass',
        ];
    }

    public function testConstructorSetsAllParametersIncludingZeroStrings(): void
    {
        $mips = new Mips([
            'id_merchant'     => '0',
            'id_entity'       => '0',
            'operator'        => '0',
            'operator_pass'   => '0',
            'salt'            => '0',
            'cipher_key'      => '0',
            'basic_auth_user' => '0',
            'basic_auth_pass' => '0',
            'user_agent'      => 'custom-agent/2.0',
            'connect_timeout' => 5,
            'timeout'         => 15,
        ]);

        $this->assertSame('0', $mips->getIdMerchant());
        $this->assertSame('0', $mips->getIdEntity());
        $this->assertSame('0', $mips->getOperator());
        $this->assertSame('0', $mips->getOperatorPass());
        $this->assertSame('0', $mips->getSalt());
        $this->assertSame('0', $mips->getCipherKey());
        $this->assertSame('0', $mips->getBasicAuthUser());
        $this->assertSame('0', $mips->getBasicAuthPass());
        $this->assertSame(5,   $mips->getConnectTimeout());
        $this->assertSame(15,  $mips->getTimeout());
        $this->assertSame('custom-agent/2.0', $mips->getUserAgent());
    }

    public function testDebugInfoRedactsSecrets(): void
    {
        $mips = new Mips($this->defaultConfig());
        $debug = $mips->__debugInfo();

        $this->assertSame('merchant-123',   $debug['id_merchant']);
        $this->assertSame('basic-user',     $debug['basic_auth_user']);
        $this->assertSame('***REDACTED***', $debug['operator_pass']);
        $this->assertSame('***REDACTED***', $debug['salt']);
        $this->assertSame('***REDACTED***', $debug['cipher_key']);
        $this->assertSame('***REDACTED***', $debug['basic_auth_pass']);

        $emptyMips = new Mips();
        $emptyDebug = $emptyMips->__debugInfo();
        $this->assertSame('', $emptyDebug['operator_pass']);
        $this->assertSame('', $emptyDebug['salt']);
        $this->assertSame('', $emptyDebug['cipher_key']);
        $this->assertSame('', $emptyDebug['basic_auth_pass']);
    }

    public function testLoadPaymentZoneSendsExpectedRequestAndDefaults(): void
    {
        $captured = [];
        $transport = static function (string $url, array $headers, string $body, array $options) use (&$captured): array {
            $captured = compact('url', 'headers', 'body', 'options');
            return [
                'status' => 200,
                'body'   => json_encode([
                    'original_message' => 'ok',
                    'answer'           => [
                        'operation_status'  => 'success',
                        'payment_zone_data' => '<iframe src="https://api.mips.mu/pay"></iframe>',
                    ],
                ], JSON_THROW_ON_ERROR),
            ];
        };

        $mips = new Mips($this->defaultConfig(), $transport);
        $response = $mips
            ->setPayload([
                'order' => [
                    'id_order' => 'INV-00011',
                    'currency' => 'MUR',
                    'amount'   => 100.50,
                ],
            ])
            ->loadPaymentZone();

        $this->assertSame('https://api.mips.mu/api/load_payment_zone', $captured['url']);
        $this->assertContains('Content-Type: application/json', $captured['headers']);
        $this->assertContains('Accept: application/json', $captured['headers']);
        $this->assertContains('Authorization: Basic ' . base64_encode('basic-user:basic-pass'), $captured['headers']);

        $sentBody = json_decode($captured['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('simple', $sentBody['request_mode']);
        $this->assertSame('web', $sentBody['touchpoint']);
        $this->assertSame([
            'id_merchant'       => 'merchant-123',
            'id_entity'         => 'entity-456',
            'id_operator'       => 'operator-789',
            'operator_password' => 'op-secret',
        ], $sentBody['authentify']);
        $this->assertSame('INV-00011', $sentBody['order']['id_order']);

        $this->assertSame('success', $response['answer']['operation_status']);
    }

    public function testLoadPaymentZonePreservesCustomRequestModeAndTouchpoint(): void
    {
        $sentBody = null;
        $transport = static function (string $url, array $headers, string $body) use (&$sentBody): array {
            $sentBody = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            return ['status' => 200, 'body' => '{"answer":{"operation_status":"success"}}'];
        };

        $mips = new Mips($this->defaultConfig(), $transport);
        $mips
            ->setPayload([
                'request_mode' => 'custom',
                'touchpoint'   => 'native_app',
            ])
            ->loadPaymentZone();

        $this->assertSame('custom',     $sentBody['request_mode']);
        $this->assertSame('native_app', $sentBody['touchpoint']);
    }

    public function testDecryptImnDataInjectsSaltCipherKeyAndCryptedData(): void
    {
        $captured = [];
        $transport = static function (string $url, array $headers, string $body) use (&$captured): array {
            $captured['url']  = $url;
            $captured['body'] = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            return [
                'status' => 200,
                'body'   => '{"status":"success","id_order":"INV-00011","amount":"100.50"}',
            ];
        };

        $mips = new Mips($this->defaultConfig(), $transport);
        $response = $mips->decryptImnData('encrypted-blob-xyz');

        $this->assertSame('https://api.mips.mu/api/decrypt_imn_data', $captured['url']);
        $this->assertSame('salt-secret',        $captured['body']['salt']);
        $this->assertSame('cipher-secret',      $captured['body']['cipher_key']);
        $this->assertSame('encrypted-blob-xyz', $captured['body']['received_crypted_data']);
        $this->assertSame('merchant-123',       $captured['body']['authentify']['id_merchant']);
        $this->assertSame('success',            $response['status']);
    }

    public function testDecryptImnDataAllowsPayloadOverrides(): void
    {
        $sentBody  = null;
        $transport = static function (string $url, array $headers, string $body) use (&$sentBody): array {
            $sentBody = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            return ['status' => 200, 'body' => '{"status":"success"}'];
        };

        $mips = new Mips($this->defaultConfig(), $transport);
        $mips
            ->setPayload([
                'salt'                  => 'override-salt',
                'cipher_key'            => 'override-cipher',
                'received_crypted_data' => 'payload-blob',
            ])
            ->decryptImnData()
        ;

        $this->assertSame('override-salt',   $sentBody['salt']);
        $this->assertSame('override-cipher', $sentBody['cipher_key']);
        $this->assertSame('payload-blob',    $sentBody['received_crypted_data']);
    }

    public function testNon2xxHttpStatusThrowsMipsException(): void
    {
        $transport = static function (): array {
            return ['status' => 401, 'body' => '{"error":"unauthorized"}'];
        };

        $mips = new Mips($this->defaultConfig(), $transport);

        try {
            $mips->loadPaymentZone();
            $this->fail('Expected MipsException was not thrown.');
        } 
        catch (MipsException $e) {
            $this->assertSame(401, $e->getHttpStatusCode());
            $this->assertSame('{"error":"unauthorized"}', $e->getResponseBody());
        }
    }

    public function testInvalidJsonResponseThrowsMipsException(): void
    {
        $transport = static function (): array {
            return ['status' => 200, 'body' => 'not-json'];
        };

        $mips = new Mips($this->defaultConfig(), $transport);

        try {
            $mips->loadPaymentZone();
            $this->fail('Expected MipsException was not thrown.');
        } 
        catch (MipsException $e) {
            $this->assertSame(200, $e->getHttpStatusCode());
            $this->assertSame('not-json', $e->getResponseBody());
            $this->assertInstanceOf(JsonException::class, $e->getPrevious());
        }
    }

    public function testNonArrayJsonResponseThrowsMipsException(): void
    {
        $transport = static function (): array {
            return ['status' => 200, 'body' => '"just-a-string"'];
        };

        $mips = new Mips($this->defaultConfig(), $transport);

        $this->expectException(MipsException::class);
        $this->expectExceptionMessage('Unexpected non-object JSON response from MIPS API.');
        $mips->loadPaymentZone();
    }

    public function testInvalidConnectTimeoutThrowsInvalidArgumentException(): void
    {
        $mips = new Mips();

        $this->expectException(InvalidArgumentException::class);
        $mips->setConnectTimeout(0);
    }

    public function testInvalidTimeoutThrowsInvalidArgumentException(): void
    {
        $mips = new Mips();

        $this->expectException(InvalidArgumentException::class);
        $mips->setTimeout(0);
    }
}
