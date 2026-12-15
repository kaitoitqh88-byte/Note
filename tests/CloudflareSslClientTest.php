<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../mini-wp-toolkit/src/CloudflareSslClient.php';

class CloudflareSslClientTest extends TestCase
{
    public function testAcceptsWildcardOriginCertificateHostnames(): void
    {
        $client = new CloudflareSslClient('test-token');
        $method = new ReflectionMethod(CloudflareSslClient::class, 'validateOriginCertificateHostname');
        $method->setAccessible(true);

        $this->assertNull($method->invoke($client, '*.example.com'));
    }

    public function testRejectsMalformedWildcardOriginCertificateHostnames(): void
    {
        $client = new CloudflareSslClient('test-token');
        $method = new ReflectionMethod(CloudflareSslClient::class, 'validateOriginCertificateHostname');
        $method->setAccessible(true);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must use the *.<domain> format');

        $method->invoke($client, 'api.*.example.com');
    }
}
