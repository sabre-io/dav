<?php

declare(strict_types=1);

namespace Sabre\CardDAV;

use Sabre\DAV;
use Sabre\HTTP;

class AddressBookQueryTest extends AbstractPluginTestCase
{
    public function testQuery()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1',
            ['Depth' => '1']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:filter>
        <c:prop-filter name="uid" />
    </c:filter>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                ],
             ],
            '/addressbooks/user1/book1/card2' => [
                404 => [
                    '{DAV:}getetag' => null,
                ],
            ],
        ], $result);
    }

    public function testQueryDepth0()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1/card1',
            ['Depth' => '0']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:filter>
        <c:prop-filter name="uid" />
    </c:filter>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                ],
             ],
        ], $result);
    }

    public function testQueryNoMatch()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1',
            ['Depth' => '1']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:filter>
        <c:prop-filter name="email" />
    </c:filter>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([], $result);
    }

    public function testQueryLimit()
    {
        $request = HTTP\Sapi::createFromServerArray([
            'REQUEST_METHOD' => 'REPORT',
            'REQUEST_URI' => '/addressbooks/user1/book1',
            'HTTP_DEPTH' => '1',
        ]);

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:filter>
        <c:prop-filter name="uid" />
    </c:filter>
    <c:limit><c:nresults>1</c:nresults></c:limit>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                ],
             ],
            '/addressbooks/user1/book1/' => [],
        ], $result);
        self::assertStringContainsString('<d:status>HTTP/1.1 507 Insufficient Storage</d:status>', $bodyAsString);
        self::assertStringContainsString('<s:cursor>card1</s:cursor>', $bodyAsString);
    }

    public function testJson()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1/card1',
            ['Depth' => '0']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <c:address-data content-type="application/vcard+json" />
      <d:getetag />
    </d:prop>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        $vobjVersion = \Sabre\VObject\Version::VERSION;

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                    '{urn:ietf:params:xml:ns:carddav}address-data' => '["vcard",[["version",{},"text","4.0"],["prodid",{},"text","-\/\/Sabre\/\/Sabre VObject '.$vobjVersion.'\/\/EN"],["uid",{},"text","12345"]]]',
                ],
             ],
        ], $result);
    }

    public function testVCard4()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1/card1',
            ['Depth' => '0']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <c:address-data content-type="text/vcard" version="4.0" />
      <d:getetag />
    </d:prop>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        $vobjVersion = \Sabre\VObject\Version::VERSION;

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                    '{urn:ietf:params:xml:ns:carddav}address-data' => "BEGIN:VCARD\r\nVERSION:4.0\r\nPRODID:-//Sabre//Sabre VObject $vobjVersion//EN\r\nUID:12345\r\nEND:VCARD\r\n",
                ],
             ],
        ], $result);
    }

    public function testAddressBookDepth0()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1',
            ['Depth' => '0']
        );

        $request->setBody(
            '<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <c:address-data content-type="application/vcard+json" />
      <d:getetag />
    </d:prop>
</c:addressbook-query>'
        );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        self::assertEquals(415, $response->status, 'Incorrect status code. Full response body:'.$response->getBodyAsString());
    }

    public function testAddressBookProperties()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book3',
            ['Depth' => '1']
        );

        $request->setBody(
            '<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <c:address-data>
          <c:prop name="FN"/>
          <c:prop name="BDAY"/>
      </c:address-data>
      <d:getetag />
    </d:prop>
</c:addressbook-query>'
        );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

        // using the client for parsing
        $client = new DAV\Client(['baseUri' => '/']);

        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([
            '/addressbooks/user1/book3/card3' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nFN:Test-Card\nEMAIL;TYPE=home:bar@example.org\nEND:VCARD").'"',
                    '{urn:ietf:params:xml:ns:carddav}address-data' => "BEGIN:VCARD\r\nVERSION:3.0\r\nUID:12345\r\nFN:Test-Card\r\nEND:VCARD\r\n",
                ],
            ],
        ], $result);
    }

    public function testQueryWithoutProp()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1',
            ['Depth' => '1']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <c:filter>
        <c:prop-filter name="uid">
            <c:text-match>12345</c:text-match>
        </c:prop-filter>
    </c:filter>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);
        self::assertStringNotContainsString('418', $bodyAsString);

        $client = new DAV\Client(['baseUri' => '/']);
        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals(['/addressbooks/user1/book1/card1'], array_keys($result));
        self::assertEquals(
            '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
            $result['/addressbooks/user1/book1/card1'][200]['{DAV:}getetag']
        );
    }

    public function testQueryLimitNotExceeded()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1',
            ['Depth' => '1']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:limit><c:nresults>2</c:nresults></c:limit>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);
        self::assertStringNotContainsString('507', $bodyAsString);

        $client = new DAV\Client(['baseUri' => '/']);
        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([
            '/addressbooks/user1/book1/card1',
            '/addressbooks/user1/book1/card2',
        ], array_keys($result));
    }

    public function testQueryLimitMinimal()
    {
        $request = new HTTP\Request(
            'REPORT',
            '/addressbooks/user1/book1',
            ['Depth' => '1', 'Prefer' => 'return=minimal']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
      <d:foo />
    </d:prop>
    <c:limit><c:nresults>1</c:nresults></c:limit>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $this->server->httpRequest = $request;
        $this->server->httpResponse = $response;

        $this->server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);
        self::assertStringContainsString('<d:status>HTTP/1.1 507 Insufficient Storage</d:status>', $bodyAsString);
        self::assertStringNotContainsString('404', $bodyAsString);

        $client = new DAV\Client(['baseUri' => '/']);
        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals([
            '/addressbooks/user1/book1/card1' => [
                200 => [
                    '{DAV:}getetag' => '"'.md5("BEGIN:VCARD\nVERSION:3.0\nUID:12345\nEND:VCARD").'"',
                ],
            ],
            '/addressbooks/user1/book1/' => [],
        ], $result);
    }

    public function testQueryLimitWithoutAddressBookQuery()
    {
        $addressBookInfo = ['id' => 'foo', 'uri' => 'book1', 'principaluri' => 'principals/user1'];
        $addressBook = new PlainAddressBookMock('book1', [
            new Card($this->backend, $addressBookInfo, ['uri' => 'card1', 'carddata' => "BEGIN:VCARD\nVERSION:3.0\nUID:1\nEND:VCARD"]),
            new Card($this->backend, $addressBookInfo, ['uri' => 'card2', 'carddata' => "BEGIN:VCARD\nVERSION:3.0\nUID:2\nEND:VCARD"]),
        ]);

        $server = new DAV\Server([$addressBook]);
        $server->sapi = new HTTP\SapiMock();
        $server->addPlugin(new Plugin());
        $server->debugExceptions = true;

        $request = new HTTP\Request(
            'REPORT',
            '/book1',
            ['Depth' => '1']
        );

        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:limit><c:nresults>1</c:nresults></c:limit>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();

        $server->httpRequest = $request;
        $server->httpResponse = $response;

        $server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);
        self::assertStringContainsString('<d:status>HTTP/1.1 507 Insufficient Storage</d:status>', $bodyAsString);

        $client = new DAV\Client(['baseUri' => '/']);
        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals(['/book1/card1', '/book1/'], array_keys($result));
        self::assertStringContainsString('<s:cursor>card1</s:cursor>', $bodyAsString);
    }

    public function testQueryCursorPaging()
    {
        $client = new DAV\Client(['baseUri' => '/']);
        $hrefs = [];
        $cursor = null;
        $requests = 0;

        do {
            $cursorXml = null === $cursor ? '' : '<s:cursor>'.$cursor.'</s:cursor>';
            $request = new HTTP\Request(
                'REPORT',
                '/addressbooks/user1/book1',
                ['Depth' => '1']
            );
            $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav" xmlns:s="http://sabredav.org/ns">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:limit><c:nresults>1</c:nresults>'.$cursorXml.'</c:limit>
</c:addressbook-query>'
            );

            $response = new HTTP\ResponseMock();
            $this->server->httpRequest = $request;
            $this->server->httpResponse = $response;
            $this->server->exec();

            $bodyAsString = $response->getBodyAsString();
            self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);

            foreach (array_keys($client->parseMultiStatus($bodyAsString)) as $href) {
                if ('/addressbooks/user1/book1/' !== $href) {
                    $hrefs[] = $href;
                }
            }

            $xml = new \SimpleXMLElement($bodyAsString);
            $xml->registerXPathNamespace('s', 'http://sabredav.org/ns');
            $cursorElements = $xml->xpath('//s:cursor');
            $cursor = $cursorElements ? (string) $cursorElements[0] : null;
            ++$requests;
        } while (null !== $cursor && $requests < 5);

        self::assertEquals(2, $requests);
        self::assertEquals([
            '/addressbooks/user1/book1/card1',
            '/addressbooks/user1/book1/card2',
        ], $hrefs);
        self::assertStringNotContainsString('507', $bodyAsString);
    }

    public function testQueryCursorWithoutAddressBookQuery()
    {
        $addressBookInfo = ['id' => 'foo', 'uri' => 'book1', 'principaluri' => 'principals/user1'];
        $addressBook = new PlainAddressBookMock('book1', [
            new Card($this->backend, $addressBookInfo, ['uri' => 'card3', 'carddata' => "BEGIN:VCARD\nVERSION:3.0\nUID:3\nEND:VCARD"]),
            new Card($this->backend, $addressBookInfo, ['uri' => 'card1', 'carddata' => "BEGIN:VCARD\nVERSION:3.0\nUID:1\nEND:VCARD"]),
            new Card($this->backend, $addressBookInfo, ['uri' => 'card2', 'carddata' => "BEGIN:VCARD\nVERSION:3.0\nUID:2\nEND:VCARD"]),
        ]);

        $server = new DAV\Server([$addressBook]);
        $server->sapi = new HTTP\SapiMock();
        $server->addPlugin(new Plugin());
        $server->debugExceptions = true;

        $request = new HTTP\Request(
            'REPORT',
            '/book1',
            ['Depth' => '1']
        );
        $request->setBody(
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav" xmlns:s="http://sabredav.org/ns">
    <d:prop>
      <d:getetag />
    </d:prop>
    <c:limit><c:nresults>1</c:nresults><s:cursor>card1</s:cursor></c:limit>
</c:addressbook-query>'
            );

        $response = new HTTP\ResponseMock();
        $server->httpRequest = $request;
        $server->httpResponse = $response;
        $server->exec();

        $bodyAsString = $response->getBodyAsString();
        self::assertEquals(207, $response->status, 'Incorrect status code. Full response body:'.$bodyAsString);
        self::assertStringContainsString('<s:cursor>card2</s:cursor>', $bodyAsString);

        $client = new DAV\Client(['baseUri' => '/']);
        $result = $client->parseMultiStatus($bodyAsString);

        self::assertEquals(['/book1/card2', '/book1/'], array_keys($result));
    }

    /**
     * Runs an addressbook-query for the getetag property.
     *
     * @param DAV\INode|DAV\INode[] $tree
     */
    private function query($tree, string $url, string $limit = '', ?callable $beforeMultiStatus = null): HTTP\ResponseMock
    {
        $server = new DAV\Server($tree);
        $server->sapi = new HTTP\SapiMock();
        $server->addPlugin(new Plugin());
        $server->debugExceptions = true;
        if ($beforeMultiStatus) {
            $server->on('beforeMultiStatus', $beforeMultiStatus);
        }

        $server->httpRequest = new HTTP\Request('REPORT', $url, ['Depth' => '1'],
'<?xml version="1.0"?>
<c:addressbook-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:carddav" xmlns:s="http://sabredav.org/ns">
    <d:prop><d:getetag /></d:prop>
    '.('' === $limit ? '' : '<c:limit>'.$limit.'</c:limit>').'
</c:addressbook-query>'
        );
        $server->httpResponse = new HTTP\ResponseMock();
        $server->exec();

        return $server->httpResponse;
    }

    /**
     * Returns the same cards as an addressbook with and without
     * IAddressBookQuery support.
     */
    private function addressBooks(array $uris): array
    {
        $info = ['id' => 'foo', 'uri' => 'book', 'principaluri' => 'principals/user1'];
        $cards = [];
        foreach ($uris as $uri) {
            $cards[$uri] = "BEGIN:VCARD\nVERSION:3.0\nUID:1\nEND:VCARD";
        }
        $backend = new Backend\Mock([], ['foo' => $cards]);
        $children = [];
        foreach ($cards as $uri => $data) {
            $children[] = new Card($backend, $info, ['uri' => $uri, 'carddata' => $data]);
        }

        return [new AddressBook($backend, $info), new PlainAddressBookMock('book', $children)];
    }

    public function testQueryNegativeLimit()
    {
        foreach ($this->addressBooks(['a', 'b']) as $addressBook) {
            $response = $this->query([$addressBook], '/book', '<c:nresults>-1</c:nresults>');
            self::assertEquals(400, $response->getStatus());
        }
    }

    public function testQueryInvalidCursor()
    {
        foreach ($this->addressBooks(['a', 'b']) as $addressBook) {
            $response = $this->query([$addressBook], '/book', '<c:nresults>1</c:nresults><s:cursor>%zz</s:cursor>');
            self::assertEquals(400, $response->getStatus());
        }
    }

    public function testQueryTruncatedEmitsBeforeMultiStatus()
    {
        foreach ($this->addressBooks(['a', 'b']) as $addressBook) {
            $response = $this->query([$addressBook], '/book', '<c:nresults>1</c:nresults>', function (&$fileProperties) {
                self::assertCount(1, $fileProperties);
                $fileProperties[0][200]['{DAV:}getetag'] = 'changed';
            });
            $body = $response->getBodyAsString();
            self::assertStringContainsString('<d:getetag>changed</d:getetag>', $body);
            self::assertStringContainsString('<d:number-of-matches-within-limits/>', $body);
        }
    }

    public function testQueryTruncatedStreaming()
    {
        list($addressBook) = $this->addressBooks(['a', 'b']);
        $previous = DAV\Server::$streamMultiStatus;
        try {
            DAV\Server::$streamMultiStatus = false;
            $expected = $this->query([$addressBook], '/book', '<c:nresults>1</c:nresults>')->getBodyAsString();
            DAV\Server::$streamMultiStatus = true;
            $response = $this->query([$addressBook], '/book', '<c:nresults>1</c:nresults>');
            self::assertIsCallable($response->getBody());
            self::assertXmlStringEqualsXmlString($expected, $response->getBodyAsString());
        } finally {
            DAV\Server::$streamMultiStatus = $previous;
        }
    }

    public function testQueryTruncatedOnRootNode()
    {
        list($addressBook) = $this->addressBooks(['a', 'b']);
        $body = $this->query($addressBook, '/', '<c:nresults>1</c:nresults>')->getBodyAsString();

        self::assertStringContainsString('<d:href>/</d:href>', $body);
        self::assertStringNotContainsString('<d:href>//</d:href>', $body);
    }

    public function testQueryCursorIsEncoded()
    {
        foreach ($this->addressBooks(["a\x01 é", 'b']) as $addressBook) {
            $body = $this->query([$addressBook], '/book', '<c:nresults>1</c:nresults>')->getBodyAsString();
            self::assertStringContainsString('<s:cursor>a%01%20%C3%A9</s:cursor>', $body);

            $body = $this->query([$addressBook], '/book', '<c:nresults>1</c:nresults><s:cursor>a%01%20%C3%A9</s:cursor>')->getBodyAsString();
            self::assertStringContainsString('<d:href>/book/b</d:href>', $body);
            self::assertStringNotContainsString('a%01', $body);
            self::assertStringNotContainsString('507', $body);
        }
    }

    public function testQueryCardDeletedMeanwhile()
    {
        list(, $plain) = $this->addressBooks(['a']);
        $addressBook = new StaleAddressBookMock('book', $plain->getChildren());

        $response = $this->query([$addressBook], '/book');
        $body = $response->getBodyAsString();
        self::assertEquals(207, $response->getStatus(), $body);
        self::assertStringContainsString('<d:href>/book/a</d:href>', $body);
        self::assertStringNotContainsString('gone', $body);
    }
}

class PlainAddressBookMock extends DAV\SimpleCollection implements IAddressBook
{
}

class StaleAddressBookMock extends PlainAddressBookMock implements IAddressBookQuery
{
    public function addressBookQuery(array $filters, $test = 'anyof', $limit = null, $cursor = null)
    {
        return ['uris' => ['a', 'gone'], 'truncated' => false, 'cursor' => null];
    }
}
