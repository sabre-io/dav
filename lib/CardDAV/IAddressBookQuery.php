<?php

declare(strict_types=1);

namespace Sabre\CardDAV;

/**
 * IAddressBookQuery.
 *
 * Implementing this interface allows an addressbook to answer an
 * addressbook-query REPORT itself, instead of the plugin loading and filtering
 * every card in the addressbook.
 *
 * @copyright Copyright (C) Sebastian Krupinski
 * @author Sebastian Krupinski
 * @license http://sabre.io/license/ Modified BSD License
 */
interface IAddressBookQuery extends IAddressBook
{
    /**
     * Performs an addressbook-query on the contents of this addressbook.
     *
     * The list of filters is specified as an array, as parsed by
     * \Sabre\CardDAV\Xml\Request\AddressBookQueryReport. $test is either
     * 'anyof' or 'allof'.
     *
     * At most $limit cards must be returned. $limit must be null or at least
     * 1; other values throw an \InvalidArgumentException. If $limit is null,
     * the implementation may still apply its own maximum.
     *
     * $cursor is a value previously returned by this method. When it is
     * given, only cards following the cards of that earlier call must be
     * returned. Results must therefore be returned in a stable order. A
     * cursor the implementation cannot have returned throws a
     * \Sabre\DAV\Exception\BadRequest.
     *
     * This method must return an array such as:
     *
     * [
     *   'uris'      => ['card1.vcf', 'card2.vcf'],
     *   'truncated' => true,
     *   'cursor'    => 'opaque-value',
     * ]
     *
     * 'uris' is a list of card names relative to this addressbook. If more
     * matching cards exist than were returned, 'truncated' must be true and
     * 'cursor' must be a string that continues the query; otherwise 'cursor'
     * must be null.
     *
     * @param string      $test
     * @param int|null    $limit
     * @param string|null $cursor
     *
     * @return array
     */
    public function addressBookQuery(array $filters, $test = 'anyof', $limit = null, $cursor = null);
}
