<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../mini-wp-toolkit/src/OriginCertificateDomainList.php';

class OriginCertificateDomainListTest extends TestCase
{
    public function testParsesOneDomainPerLineAndIgnoresBlanksAndDuplicates(): void
    {
        $this->assertSame(
            ['example.com', 'shop.example.com'],
            OriginCertificateDomainList::parse(" Example.COM \n\nshop.example.com\nexample.com\n")
        );
    }

    public function testRejectsAnInvalidDomainWithItsLineNumber(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('line 2');

        OriginCertificateDomainList::parse("example.com\nwww.example.com");
    }

    public function testRejectsMoreThanTwentyUniqueDomains(): void
    {
        $domains = [];
        for ($index = 1; $index <= 21; $index++) {
            $domains[] = 'site' . $index . '.example.com';
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('maximum of 20');

        OriginCertificateDomainList::parse(implode("\n", $domains));
    }
}
