<?php

declare(strict_types=1);

namespace Sabre\CardDAV;

use Sabre\DAV;
use Sabre\HTTP;

class MultiGetTest extends AbstractPluginTestCase
{
    public function testMultiGet()
    {
        $request = HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'REPORT',
            'REQUEST_URI' => '/addressbooks/user1/book1',
        ]);

        $request->setBody(
            '<?xml version="1.0"?>
<c:addressbook-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
      <c:address-data />
    </d:prop>
    <d:href>/addressbooks/user1/book1/card1</d:href>
</c:addressbook-multiget>'
        );

        $response = new HTTP\Response();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->getStatus(), 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                    '{urn:ietf:params:xml:ns:carddav}address-data' => "BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD",
                ],
            ],
        ], $result);
    }

    public function testMultiGetVCard4()
    {
        $request = HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'REPORT',
            'REQUEST_URI' => '/addressbooks/user1/book1',
        ]);

        $request->setBody(
            '<?xml version="1.0"?>
<c:addressbook-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
      <c:address-data content-type="text/vcard" version="4.0" />
    </d:prop>
    <d:href>/addressbooks/user1/book1/card1</d:href>
</c:addressbook-multiget>'
        );

        $response = new HTTP\Response();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->getStatus(), 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        $prodId = 'PRODID:-//Sabre//Sabre VObject '.\Sabre\VObject\Version::VERSION.'//EN';

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                    '{urn:ietf:params:xml:ns:carddav}address-data' => "BEGIN:VCARD\r\nVERSION:4.0\r\n$prodId\r\nUID:12345\r\nEND:VCARD\r\n",
                ],
            ],
        ], $result);
    }

    /**
     * @dataProvider versionlessCardProvider
     */
    public function testMultiGetCardWithoutVersion(string $addressData, string $expected)
    {
        $this->backend->createCard('foo', 'noversion', "BEGIN:VCARD\nFN:No Version\nUID:67890\nEND:VCARD");

        $request = new HTTP\Request('REPORT', '/addressbooks/user1/book1');
        $request->setBody(
            '<?xml version="1.0"?>
<c:addressbook-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      '.$addressData.'
    </d:prop>
    <d:href>/addressbooks/user1/book1/card1</d:href>
    <d:href>/addressbooks/user1/book1/noversion</d:href>
</c:addressbook-multiget>'
        );

        $response = new HTTP\Response();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->getStatus(), 'Incorrect status code. Full response body:'.$bodyAsString);

        $client = new DAV\Client(['baseUri' => '/']);
        $result = $client->parseMultiStatus($bodyAsString);

        self::assertCount(2, $result);
        self::assertSame(
            $expected,
            $result['/addressbooks/user1/book1/noversion'][200]['{urn:ietf:params:xml:ns:carddav}address-data']
        );
    }

    public function versionlessCardProvider(): array
    {
        $stored = "BEGIN:VCARD\nFN:No Version\nUID:67890\nEND:VCARD";

        return [
            'vcard3' => ['<c:address-data />', $stored],
            'vcard4' => ['<c:address-data content-type="text/vcard" version="4.0" />', $stored],
            'jcard' => [
                '<c:address-data content-type="application/vcard+json" />',
                '["vcard",[["fn",{},"text","No Version"],["uid",{},"text","67890"]]]',
            ],
        ];
    }
}
