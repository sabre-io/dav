<?php

declare(strict_types=1);

namespace Sabre\CardDAV\Backend;

/**
 * addressbook-query support for CardDAV backends.
 *
 * Backends implementing this interface answer addressbook-query REPORTs
 * themselves, which allows them to filter and limit cards in storage instead
 * of returning every card in the addressbook.
 *
 * @copyright Copyright (C) Sebastian Krupinski
 * @author Sebastian Krupinski
 * @license http://sabre.io/license/ Modified BSD License
 */
interface QuerySupport extends BackendInterface
{
    /**
     * Performs an addressbook-query on the specified addressbook.
     *
     * The arguments and return value are the same as for
     * \Sabre\CardDAV\IAddressBookQuery::addressBookQuery(), with the
     * addressbook id passed as the first argument.
     *
     * @param mixed       $addressBookId
     * @param string      $test
     * @param int|null    $limit
     * @param string|null $cursor
     *
     * @return array
     */
    public function addressBookQuery($addressBookId, array $filters, $test = 'anyof', $limit = null, $cursor = null);
}
