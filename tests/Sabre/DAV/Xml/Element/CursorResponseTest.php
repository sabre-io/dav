<?php

declare(strict_types=1);

namespace Sabre\DAV\Xml\Element;

use Sabre\DAV;

class CursorResponseTest extends DAV\Xml\AbstractXmlTestCase
{
    protected $namespaceMap = ['DAV:' => 'd', 'http://sabredav.org/ns' => 's'];

    public function testSerialize()
    {
        $response = new CursorResponse('book/', 'abc');

        self::assertEquals('book/', $response->getHref());
        self::assertEquals('507', $response->getHttpStatus());
        self::assertEquals('abc', $response->getCursor());

        $xml = $this->write(['{DAV:}root' => ['{DAV:}response' => $response]]);

        self::assertXmlStringEqualsXmlString(
'<?xml version="1.0"?>
<d:root xmlns:d="DAV:" xmlns:s="http://sabredav.org/ns">
  <d:response>
    <d:href>/book/</d:href>
    <d:status>HTTP/1.1 507 Insufficient Storage</d:status>
    <d:error><d:number-of-matches-within-limits/></d:error>
    <s:cursor>abc</s:cursor>
  </d:response>
</d:root>
', $xml);
    }
}
