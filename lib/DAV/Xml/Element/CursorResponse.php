<?php

declare(strict_types=1);

namespace Sabre\DAV\Xml\Element;

use Sabre\DAV;
use Sabre\Xml\Writer;

/**
 * CursorResponse.
 *
 * The 507 {DAV:}response for the request-URI of a truncated REPORT result,
 * such as an addressbook-query (RFC 6352, section 8.6.2). It carries the
 * {DAV:}number-of-matches-within-limits precondition and a
 * {http://sabredav.org/ns}cursor element that the client sends back to fetch
 * the next results.
 *
 * @copyright Copyright (C) Sebastian Krupinski
 * @author Sebastian Krupinski
 * @license http://sabre.io/license/ Modified BSD License
 */
class CursorResponse extends Response
{
    /**
     * @var string
     */
    protected $cursor;

    /**
     * @param string $href
     * @param string $cursor
     */
    public function __construct($href, $cursor)
    {
        parent::__construct($href, [], '507');
        $this->cursor = $cursor;
    }

    /**
     * Returns the cursor.
     *
     * @return string
     */
    public function getCursor()
    {
        return $this->cursor;
    }

    /**
     * The serialize method is called during xml writing.
     */
    public function xmlSerialize(Writer $writer): void
    {
        parent::xmlSerialize($writer);
        $writer->writeElement('{DAV:}error', ['{DAV:}number-of-matches-within-limits' => null]);
        $writer->writeElement('{'.DAV\Server::NS_SABREDAV.'}cursor', $this->cursor);
    }
}
