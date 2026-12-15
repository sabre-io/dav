<?php

declare(strict_types=1);

namespace Sabre\CalDAV\Schedule;

use Sabre\CalDAV\ICalendar;
use Sabre\CalDAV\ICalendarObject;
use Sabre\CalDAV\Xml\Property\ScheduleCalendarTransp;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\NotImplemented;
use Sabre\DAV\INode;
use Sabre\DAV\PropFind;
use Sabre\DAV\PropPatch;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\DAV\Sharing;
use Sabre\DAV\Xml\Property\LocalHref;
use Sabre\DAVACL;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\VObject;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\ITip\Broker;
use Sabre\VObject\ITip\Message;
use Sabre\VObject\Reader;

/**
 * CalDAV scheduling plugin.
 * =========================.
 *
 * This plugin provides the functionality added by the "Scheduling Extensions
 * to CalDAV" standard, as defined in RFC6638.
 *
 * calendar-auto-schedule largely works by intercepting a users request to
 * update their local calendar. If a user creates a new event with attendees,
 * this plugin is supposed to grab the information from that event, and notify
 * the attendees of this.
 *
 * There's 3 possible transports for this:
 * * local delivery
 * * delivery through email (iMip)
 * * server-to-server delivery (iSchedule)
 *
 * iMip is simply, because we just need to add the iTip message as an email
 * attachment. Local delivery is harder, because we both need to add this same
 * message to a local DAV inbox, as well as live-update the relevant events.
 *
 * iSchedule is something for later.
 *
 * @copyright Copyright (C) fruux GmbH (https://fruux.com/)
 * @author Evert Pot (http://evertpot.com/)
 * @license http://sabre.io/license/ Modified BSD License
 */
class Plugin extends ServerPlugin
{
    /**
     * This is the official CalDAV namespace.
     */
    public const NS_CALDAV = 'urn:ietf:params:xml:ns:caldav';

    /**
     * Reference to main Server object.
     */
    protected Server $server;

    /**
     * Returns a list of features for the DAV: HTTP header.
     */
    public function getFeatures(): array
    {
        return ['calendar-auto-schedule', 'calendar-availability'];
    }

    /**
     * Returns the name of the plugin.
     *
     * Using this name other plugins will be able to access other plugins
     * using Server::getPlugin
     */
    public function getPluginName(): string
    {
        return 'caldav-schedule';
    }

    /**
     * Initializes the plugin.
     */
    public function initialize(Server $server): void
    {
        $this->server = $server;
        $server->on('method:POST', [$this, 'httpPost']);
        $server->on('propFind', [$this, 'propFind']);
        $server->on('propPatch', [$this, 'propPatch']);
        $server->on('calendarObjectChange', [$this, 'calendarObjectChange']);
        $server->on('beforeUnbind', [$this, 'beforeUnbind']);
        $server->on('schedule', [$this, 'scheduleLocalDelivery']);
        $server->on('getSupportedPrivilegeSet', [$this, 'getSupportedPrivilegeSet']);

        $ns = '{'.self::NS_CALDAV.'}';

        /*
         * This information ensures that the {DAV:}resourcetype property has
         * the correct values.
         */
        $server->resourceTypeMapping[IOutbox::class] = $ns.'schedule-outbox';
        $server->resourceTypeMapping[IInbox::class] = $ns.'schedule-inbox';

        /*
         * Properties we protect are made read-only by the server.
         */
        array_push($server->protectedProperties,
            $ns.'schedule-inbox-URL',
            $ns.'schedule-outbox-URL',
            $ns.'calendar-user-address-set',
            $ns.'calendar-user-type',
            $ns.'schedule-default-calendar-URL'
        );
    }

    /**
     * Use this method to tell the server this plugin defines additional
     * HTTP methods.
     *
     * This method is passed a uri. It should only return HTTP methods that are
     * available for the specified uri.
     */
    public function getHTTPMethods(string $uri): array
    {
        try {
            $node = $this->server->tree->getNodeForPath($uri);
        } catch (NotFound $e) {
            return [];
        }

        if ($node instanceof IOutbox) {
            return ['POST'];
        }

        return [];
    }

    /**
     * This method handles POST request for the outbox.
     *
     * @return bool
     */
    public function httpPost(RequestInterface $request, ResponseInterface $response)
    {
        // Checking if this is a text/calendar content type
        $contentType = $request->getHeader('Content-Type');
        if (!$contentType || 0 !== strpos($contentType, 'text/calendar')) {
            return;
        }

        $path = $request->getPath();

        // Checking if we're talking to an outbox
        try {
            $node = $this->server->tree->getNodeForPath($path);
        } catch (NotFound $e) {
            return;
        }
        if (!$node instanceof IOutbox) {
            return;
        }

        $this->server->transactionType = 'post-caldav-outbox';
        $this->outboxRequest($node, $request, $response);

        // Returning false breaks the event chain and tells the server we've
        // handled the request.
        return false;
    }

    /**
     * This method handler is invoked during fetching of properties.
     *
     * We use this event to add calendar-auto-schedule-specific properties.
     */
    public function propFind(PropFind $propFind, INode $node)
    {
        if ($node instanceof DAVACL\IPrincipal) {
            $caldavPlugin = $this->server->getPlugin('caldav');
            $principalUrl = $node->getPrincipalUrl();

            // schedule-outbox-URL property
            $propFind->handle('{'.self::NS_CALDAV.'}schedule-outbox-URL', function () use ($principalUrl, $caldavPlugin) {
                $calendarHomePath = $caldavPlugin->getCalendarHomeForPrincipal($principalUrl);
                if (!$calendarHomePath) {
                    return null;
                }
                $outboxPath = $calendarHomePath.'/outbox/';

                return new LocalHref($outboxPath);
            });
            // schedule-inbox-URL property
            $propFind->handle('{'.self::NS_CALDAV.'}schedule-inbox-URL', function () use ($principalUrl, $caldavPlugin) {
                $calendarHomePath = $caldavPlugin->getCalendarHomeForPrincipal($principalUrl);
                if (!$calendarHomePath) {
                    return null;
                }
                $inboxPath = $calendarHomePath.'/inbox/';

                return new LocalHref($inboxPath);
            });

            $propFind->handle('{'.self::NS_CALDAV.'}schedule-default-calendar-URL', function () use ($principalUrl, $caldavPlugin) {
                // We don't support customizing this property yet, so in the
                // meantime we just grab the first calendar in the home-set.
                $calendarHomePath = $caldavPlugin->getCalendarHomeForPrincipal($principalUrl);

                if (!$calendarHomePath) {
                    return null;
                }

                $sccs = '{'.self::NS_CALDAV.'}supported-calendar-component-set';

                $result = $this->server->getPropertiesForPath($calendarHomePath, [
                    '{DAV:}resourcetype',
                    '{DAV:}share-access',
                    $sccs,
                ], 1);

                foreach ($result as $child) {
                    if (!isset($child[200]['{DAV:}resourcetype']) || !$child[200]['{DAV:}resourcetype']->is('{'.self::NS_CALDAV.'}calendar')) {
                        // Node is either not a calendar
                        continue;
                    }
                    if (isset($child[200]['{DAV:}share-access'])) {
                        $shareAccess = $child[200]['{DAV:}share-access']->getValue();
                        if (Sharing\Plugin::ACCESS_NOTSHARED !== $shareAccess && Sharing\Plugin::ACCESS_SHAREDOWNER !== $shareAccess) {
                            // Node is a shared node, not owned by the relevant
                            // user.
                            continue;
                        }
                    }
                    if (!isset($child[200][$sccs]) || in_array('VEVENT', $child[200][$sccs]->getValue())) {
                        // Either there is no supported-calendar-component-set
                        // (which is fine) or we found one that supports VEVENT.
                        return new LocalHref($child['href']);
                    }
                }
            });

            // The server currently reports every principal to be of type
            // 'INDIVIDUAL'
            $propFind->handle('{'.self::NS_CALDAV.'}calendar-user-type', function () {
                return 'INDIVIDUAL';
            });
        }

        // Mapping the old property to the new property.
        $propFind->handle('{http://calendarserver.org/ns/}calendar-availability', function () use ($propFind, $node) {
            // In case it wasn't clear, the only difference is that we map the
            // old property to a different namespace.
            $availProp = '{'.self::NS_CALDAV.'}calendar-availability';
            $subPropFind = new PropFind(
                $propFind->getPath(),
                [$availProp]
            );

            $this->server->getPropertiesByNode(
                $subPropFind,
                $node
            );

            $propFind->set(
                '{http://calendarserver.org/ns/}calendar-availability',
                $subPropFind->get($availProp),
                $subPropFind->getStatus($availProp)
            );
        });
    }

    /**
     * This method is called during property updates.
     */
    public function propPatch(string $path, PropPatch $propPatch): void
    {
        // Mapping the old property to the new property.
        $propPatch->handle('{http://calendarserver.org/ns/}calendar-availability', function ($value) use ($path) {
            $availProp = '{'.self::NS_CALDAV.'}calendar-availability';
            $subPropPatch = new PropPatch([$availProp => $value]);
            $this->server->emit('propPatch', [$path, $subPropPatch]);
            $subPropPatch->commit();

            return $subPropPatch->getResult()[$availProp];
        });
    }

    /**
     * This method is triggered whenever there was a calendar object gets
     * created or updated.
     *
     * @param RequestInterface  $request      HTTP request
     * @param ResponseInterface $response     HTTP Response
     * @param VCalendar         $vCal         Parsed iCalendar object
     * @param mixed             $calendarPath Path to calendar collection
     * @param mixed             $modified     the iCalendar object has been touched
     * @param mixed             $isNew        Whether this was a new item or we're updating one
     */
    public function calendarObjectChange(RequestInterface $request, ResponseInterface $response, VCalendar $vCal, $calendarPath, &$modified, $isNew)
    {
        if (!$this->scheduleReply($this->server->httpRequest)) {
            return;
        }

        $calendarNode = $this->server->tree->getNodeForPath($calendarPath);

        $addresses = $this->getAddressesForPrincipal(
            $calendarNode->getOwner()
        );

        if (!$isNew) {
            $node = $this->server->tree->getNodeForPath($request->getPath());
            $oldObj = Reader::read($node->get());
        } else {
            $oldObj = null;
        }

        $this->processICalendarChange($oldObj, $vCal, $addresses, [], $modified);

        if ($oldObj) {
            // Destroy circular references so PHP will GC the object.
            $oldObj->destroy();
        }
    }

    /**
     * This method is responsible for delivering the ITip message.
     */
    public function deliver(Message $iTipMessage): void
    {
        $this->server->emit('schedule', [$iTipMessage]);
        if (!$iTipMessage->scheduleStatus) {
            $iTipMessage->scheduleStatus = '5.2;There was no system capable of delivering the scheduling message';
        }
        // In case the change was considered 'insignificant', we are going to
        // remove any error statuses, if any. See ticket #525.
        list($baseCode) = explode('.', $iTipMessage->scheduleStatus);
        if (!$iTipMessage->significantChange && in_array($baseCode, ['3', '5'])) {
            $iTipMessage->scheduleStatus = null;
        }
    }

    /**
     * This method is triggered before a file gets deleted.
     *
     * We use this event to make sure that when this happens, attendees get
     * cancellations, and organizers get 'DECLINED' statuses.
     */
    public function beforeUnbind(string $path): void
    {
        // FIXME: We shouldn't trigger this functionality when we're issuing a
        // MOVE. This is a hack.
        if ('MOVE' === $this->server->httpRequest->getMethod()) {
            return;
        }

        $node = $this->server->tree->getNodeForPath($path);

        if (!$node instanceof ICalendarObject || $node instanceof ISchedulingObject) {
            return;
        }

        if (!$this->scheduleReply($this->server->httpRequest)) {
            return;
        }

        $addresses = $this->getAddressesForPrincipal(
            $node->getOwner()
        );

        $broker = $this->createITipBroker();
        $messages = $broker->parseEvent(null, $addresses, $node->get());

        foreach ($messages as $message) {
            $this->deliver($message);
        }
    }

    /**
     * Event handler for the 'schedule' event.
     *
     * This handler attempts to look at local accounts to deliver the
     * scheduling object.
     */
    public function scheduleLocalDelivery(Message $iTipMessage): void
    {
        $aclPlugin = $this->server->getPlugin('acl');

        // Local delivery is not available if the ACL plugin is not loaded.
        if (!$aclPlugin) {
            return;
        }

        $caldavNS = '{'.self::NS_CALDAV.'}';

        $principalUri = $aclPlugin->getPrincipalByUri($iTipMessage->recipient);
        if (!$principalUri) {
            $iTipMessage->scheduleStatus = '3.7;Could not find principal.';

            return;
        }

        // We found a principal URL, now we need to find its inbox.
        // Unfortunately we may not have sufficient privileges to find this, so
        // we are temporarily turning off ACL to let this come through.
        //
        // Once we support PHP 5.5, this should be wrapped in a try..finally
        // block so we can ensure that this privilege gets added again after.
        $this->server->removeListener('propFind', [$aclPlugin, 'propFind']);

        $result = $this->server->getProperties(
            $principalUri,
            [
                '{DAV:}principal-URL',
                $caldavNS.'calendar-home-set',
                $caldavNS.'schedule-inbox-URL',
                $caldavNS.'schedule-default-calendar-URL',
                '{http://sabredav.org/ns}email-address',
            ]
        );

        // Re-registering the ACL event
        $this->server->on('propFind', [$aclPlugin, 'propFind'], 20);

        if (!isset($result[$caldavNS.'schedule-inbox-URL'])) {
            $iTipMessage->scheduleStatus = '5.2;Could not find local inbox';

            return;
        }
        if (!isset($result[$caldavNS.'calendar-home-set'])) {
            $iTipMessage->scheduleStatus = '5.2;Could not locate a calendar-home-set';

            return;
        }
        if (!isset($result[$caldavNS.'schedule-default-calendar-URL'])) {
            $iTipMessage->scheduleStatus = '5.2;Could not find a schedule-default-calendar-URL property';

            return;
        }

        $calendarPath = $result[$caldavNS.'schedule-default-calendar-URL']->getHref();
        $homePath = $result[$caldavNS.'calendar-home-set']->getHref();
        $inboxPath = $result[$caldavNS.'schedule-inbox-URL']->getHref();

        if ('REPLY' === $iTipMessage->method) {
            $privilege = 'schedule-deliver-reply';
        } else {
            $privilege = 'schedule-deliver-invite';
        }

        if (!$aclPlugin->checkPrivileges($inboxPath, $caldavNS.$privilege, DAVACL\Plugin::R_PARENT, false)) {
            $iTipMessage->scheduleStatus = '3.8;insufficient privileges: '.$privilege.' is required on the recipient schedule inbox.';

            return;
        }

        // Next, we're going to find out if the item already exits in one of
        // the users' calendars.
        $uid = $iTipMessage->uid;

        $newFileName = 'sabredav-'.\Sabre\DAV\UUIDUtil::getUUID().'.ics';

        $home = $this->server->tree->getNodeForPath($homePath);
        $inbox = $this->server->tree->getNodeForPath($inboxPath);

        $currentObject = null;
        $objectNode = null;
        $oldICalendarData = null;
        $isNewNode = false;

        $result = $home->getCalendarObjectByUID($uid);
        if ($result) {
            // There was an existing object, we need to update probably.
            $objectPath = $homePath.'/'.$result;
            $objectNode = $this->server->tree->getNodeForPath($objectPath);
            $oldICalendarData = $objectNode->get();
            $currentObject = Reader::read($oldICalendarData);
        } else {
            $isNewNode = true;
        }

        $broker = $this->createITipBroker();
        $newObject = $broker->processMessage($iTipMessage, $currentObject);

        $inbox->createFile($newFileName, $iTipMessage->message->serialize());

        if (!$newObject) {
            // We received an iTip message referring to a UID that we don't
            // have in any calendars yet, and processMessage did not give us a
            // calendarobject back.
            //
            // The implication is that processMessage did not understand the
            // iTip message.
            $iTipMessage->scheduleStatus = '5.0;iTip message was not processed by the server, likely because we didn\'t understand it.';

            return;
        }

        // Note that we are bypassing ACL on purpose by calling this directly.
        // We may need to look a bit deeper into this later. Supporting ACL
        // here would be nice.
        if ($isNewNode) {
            $calendar = $this->server->tree->getNodeForPath($calendarPath);
            $calendar->createFile($newFileName, $newObject->serialize());
        } else {
            // If the message was a reply, we may have to inform other
            // attendees of this attendees status. Therefore we're shooting off
            // another itipMessage.
            if ('REPLY' === $iTipMessage->method) {
                $this->processICalendarChange(
                    $oldICalendarData,
                    $newObject,
                    [$iTipMessage->recipient],
                    [$iTipMessage->sender]
                );
            }
            $objectNode->put($newObject->serialize());
        }
        $iTipMessage->scheduleStatus = '1.2;Message delivered locally';
    }

    /**
     * This method is triggered whenever a subsystem requests the privileges
     * that are supported on a particular node.
     *
     * We need to add a number of privileges for scheduling purposes.
     */
    public function getSupportedPrivilegeSet(INode $node, array &$supportedPrivilegeSet): void
    {
        $ns = '{'.self::NS_CALDAV.'}';
        if ($node instanceof IOutbox) {
            $supportedPrivilegeSet[$ns.'schedule-send'] = [
                'abstract' => false,
                'aggregates' => [
                    $ns.'schedule-send-invite' => [
                        'abstract' => false,
                        'aggregates' => [],
                    ],
                    $ns.'schedule-send-reply' => [
                        'abstract' => false,
                        'aggregates' => [],
                    ],
                    $ns.'schedule-send-freebusy' => [
                        'abstract' => false,
                        'aggregates' => [],
                    ],
                    // Privilege from an earlier scheduling draft, but still
                    // used by some clients.
                    $ns.'schedule-post-vevent' => [
                        'abstract' => false,
                        'aggregates' => [],
                    ],
                ],
            ];
        }
        if ($node instanceof IInbox) {
            $supportedPrivilegeSet[$ns.'schedule-deliver'] = [
                'abstract' => false,
                'aggregates' => [
                    $ns.'schedule-deliver-invite' => [
                        'abstract' => false,
                        'aggregates' => [],
                    ],
                    $ns.'schedule-deliver-reply' => [
                        'abstract' => false,
                        'aggregates' => [],
                    ],
                    $ns.'schedule-query-freebusy' => [
                        'abstract' => false,
                        'aggregates' => [],
                    ],
                ],
            ];
        }
    }

    /**
     * This method looks at an old iCalendar object, a new iCalendar object and
     * starts sending scheduling messages based on the changes.
     *
     * A list of addresses needs to be specified, so the system knows who made
     * the update, because the behavior may be different based on if it's an
     * attendee or an organizer.
     *
     * This method may update $newObject to add any status changes.
     *
     * @param VCalendar|string|null $oldObject
     * @param array                 $ignore    any addresses to not send messages to
     * @param bool                  $modified  a marker to indicate that the original object modified by this process
     */
    protected function processICalendarChange($oldObject, VCalendar $newObject, array $addresses, array $ignore = [], &$modified = false): void
    {
        if (is_string($oldObject)) {
            $oldObject = Reader::read($oldObject);
        }

        // Do this before the messages are created, so that the attendees
        // also receive the reset PARTSTAT.
        if ($oldObject) {
            $this->resetPartStatOnReschedule($oldObject, $newObject, $addresses);
        }

        $broker = $this->createITipBroker();
        $messages = $broker->parseEvent($newObject, $addresses, $oldObject);

        if ($messages) {
            $modified = true;
        }

        foreach ($messages as $message) {
            if (in_array($message->recipient, $ignore)) {
                continue;
            }

            $this->deliver($message);

            if (isset($newObject->VEVENT->ORGANIZER) && ($newObject->VEVENT->ORGANIZER->getNormalizedValue() === $message->recipient)) {
                if ($message->scheduleStatus) {
                    $newObject->VEVENT->ORGANIZER['SCHEDULE-STATUS'] = $message->getScheduleStatus();
                }
                unset($newObject->VEVENT->ORGANIZER['SCHEDULE-FORCE-SEND']);
            } else {
                if (isset($newObject->VEVENT->ATTENDEE)) {
                    foreach ($newObject->VEVENT->ATTENDEE as $attendee) {
                        if ($attendee->getNormalizedValue() === $message->recipient) {
                            if ($message->scheduleStatus) {
                                $attendee['SCHEDULE-STATUS'] = $message->getScheduleStatus();
                            }
                            unset($attendee['SCHEDULE-FORCE-SEND']);
                            break;
                        }
                    }
                }
            }
        }
    }

    /**
     * Sets PARTSTAT to NEEDS-ACTION for every attendee, except the organizer,
     * in each event that the organizer moved to another time. A PARTSTAT that
     * the organizer changed at the same time is kept.
     *
     * Attendees then have to accept or decline the new time again.
     * See RFC 6638, Section 3.2.8.
     *
     * @param list<string> $addresses addresses of the user making the change
     */
    protected function resetPartStatOnReschedule(VCalendar $oldObject, VCalendar $newObject, array $addresses): void
    {
        // Only the organizer can reschedule.
        if (!isset($newObject->VEVENT->ORGANIZER) || !in_array($newObject->VEVENT->ORGANIZER->getNormalizedValue(), $addresses)) {
            return;
        }

        // A recurring event has one VEVENT for the series and one for each
        // changed occurrence. We match them up by their RECURRENCE-ID.
        $oldEvents = [];
        foreach ($oldObject->select('VEVENT') as $event) {
            $oldEvents[$this->getRecurrenceKey($event)] = $event;
        }
        $newMaster = $newObject->getBaseComponent('VEVENT');

        foreach ($newObject->select('VEVENT') as $event) {
            try {
                $rescheduled = $this->isEventRescheduled($event, $oldEvents, $newMaster);
            } catch (VObject\InvalidDataException $e) {
                // We could not read the dates, so we cannot tell if the time
                // changed. Ask the attendees again, to be on the safe side.
                $rescheduled = true;
            }
            if (!$rescheduled) {
                continue;
            }

            $oldPartStats = $this->getPartStats($this->findOldEvent($event, $oldEvents, $newMaster));
            foreach ($event->select('ATTENDEE') as $attendee) {
                // Do not touch the organizer, who may also be an attendee.
                if (in_array($attendee->getNormalizedValue(), $addresses)) {
                    continue;
                }
                // The server does not handle scheduling for this attendee.
                if (isset($attendee['SCHEDULE-AGENT']) && 'SERVER' !== strtoupper((string) $attendee['SCHEDULE-AGENT'])) {
                    continue;
                }
                // Keep a PARTSTAT that the organizer set in this change.
                if (($oldPartStats[$attendee->getNormalizedValue()] ?? null) !== $this->getPartStat($attendee)) {
                    continue;
                }
                $attendee['PARTSTAT'] = 'NEEDS-ACTION';
            }
        }
    }

    /**
     * Returns the version of an event from before the change.
     *
     * If the series moved, the client may have moved the RECURRENCE-ID of an
     * occurrence with it. For a new occurrence, this is the series.
     *
     * This is a guess: if the series moves by exactly its interval, or to
     * another day, the wrong event or the series may be returned.
     *
     * @param VEvent[] $oldEvents the events before the change, by RECURRENCE-ID
     */
    protected function findOldEvent(VEvent $event, array $oldEvents, ?VEvent $newMaster): ?VEvent
    {
        $oldMaster = $oldEvents['master'] ?? null;
        try {
            $key = $this->getRecurrenceKey($event);
            if (isset($oldEvents[$key])) {
                return $oldEvents[$key];
            }
            if (is_int($key) && isset($oldMaster->DTSTART, $newMaster->DTSTART)) {
                $shift = $newMaster->DTSTART->getDateTime()->getTimestamp() - $oldMaster->DTSTART->getDateTime()->getTimestamp();
                if (isset($oldEvents[$key - $shift])) {
                    return $oldEvents[$key - $shift];
                }
            }
        } catch (VObject\InvalidDataException $e) {
        }

        return $oldMaster;
    }

    /**
     * Returns the PARTSTAT of each attendee of an event, by address.
     *
     * @return array<string, string>
     */
    protected function getPartStats(?VEvent $event): array
    {
        $partStats = [];
        if ($event) {
            foreach ($event->select('ATTENDEE') as $attendee) {
                $partStats[$attendee->getNormalizedValue()] = $this->getPartStat($attendee);
            }
        }

        return $partStats;
    }

    protected function getPartStat(VObject\Property $attendee): string
    {
        return isset($attendee['PARTSTAT']) ? strtoupper((string) $attendee['PARTSTAT']) : 'NEEDS-ACTION';
    }

    /**
     * Returns the RECURRENCE-ID of an event as a timestamp, or 'master' for
     * the main event.
     *
     * @return int|string
     */
    protected function getRecurrenceKey(VEvent $event)
    {
        if (!isset($event->{'RECURRENCE-ID'})) {
            return 'master';
        }

        return $event->{'RECURRENCE-ID'}->getDateTime()->getTimestamp();
    }

    /**
     * Checks if the organizer moved an event, or one occurrence of a series,
     * to another time.
     *
     * @param VEvent[] $oldEvents the events before the change, by RECURRENCE-ID
     */
    protected function isEventRescheduled(VEvent $event, array $oldEvents, ?VEvent $newMaster): bool
    {
        $key = $this->getRecurrenceKey($event);
        if (isset($oldEvents[$key])) {
            return $this->isRescheduled($oldEvents[$key], $event);
        }

        // The RECURRENCE-ID is new. If an event had the same start and end
        // before, only the RECURRENCE-ID was rewritten.
        $startAndEnd = $this->getStartAndEnd($event);
        foreach ($oldEvents as $oldEvent) {
            if ($this->getStartAndEnd($oldEvent) === $startAndEnd) {
                return false;
            }
        }

        if (!isset($oldEvents['master'])) {
            return false;
        }
        $oldMaster = $oldEvents['master'];

        // If the series starts or ends at a different time, the occurrence
        // was at a different time before.
        if ($newMaster && $this->getStartAndEnd($oldMaster) !== $this->getStartAndEnd($newMaster)) {
            return true;
        }

        return $this->isMovedOccurrence($oldMaster, $event);
    }

    /**
     * Checks if the new version of an event starts or ends at a different
     * time, or if its recurrence rules add occurrences.
     */
    protected function isRescheduled(VEvent $old, VEvent $new): bool
    {
        if ($this->getStartAndEnd($old) !== $this->getStartAndEnd($new)) {
            return true;
        }

        // RDATE adds single occurrences. A new date is a new occurrence.
        if (array_diff($this->getTimestamps($new, 'RDATE'), $this->getTimestamps($old, 'RDATE'))) {
            return true;
        }

        // EXDATE removes single occurrences. If a date is no longer excluded,
        // that occurrence comes back.
        if (array_diff($this->getTimestamps($old, 'EXDATE'), $this->getTimestamps($new, 'EXDATE'))) {
            return true;
        }

        return $this->ruleAddsOccurrences($old, $new);
    }

    /**
     * Checks if a changed RRULE adds occurrences.
     *
     * If the rhythm of the rule changes (for example FREQ, INTERVAL or BYDAY),
     * we always treat it as a reschedule. If only the end of the series
     * changes (COUNT or UNTIL), only a later end adds occurrences.
     */
    protected function ruleAddsOccurrences(VEvent $old, VEvent $new): bool
    {
        if (!isset($new->RRULE)) {
            // Without a rule there is nothing that could add occurrences.
            // RDATE is checked separately.
            return false;
        }
        if (!isset($old->RRULE)) {
            return true;
        }

        $oldRule = $this->getRuleParts($old->RRULE);
        $newRule = $this->getRuleParts($new->RRULE);
        $oldEnd = $this->getRuleEnd($oldRule);
        $newEnd = $this->getRuleEnd($newRule);

        // Compare the rhythm of the rules without their end.
        unset($oldRule['COUNT'], $oldRule['UNTIL'], $newRule['COUNT'], $newRule['UNTIL']);
        if ($oldRule !== $newRule) {
            return true;
        }

        // The rhythm is the same. Compare where the series ends.
        if (null === $newEnd) {
            // The series is now endless. It adds occurrences if it ended before.
            return null !== $oldEnd;
        }
        if (null === $oldEnd) {
            // The endless series now ends. This only removes occurrences.
            return false;
        }
        if ($oldEnd['type'] !== $newEnd['type']) {
            // Switching between COUNT and UNTIL. We cannot easily compare the
            // two, so we treat it as a reschedule.
            return true;
        }

        return $newEnd['value'] > $oldEnd['value'];
    }

    /**
     * Returns the parts of an RRULE in a form that can be compared.
     *
     * @return array<string, string>
     */
    protected function getRuleParts(VObject\Property\ICalendar\Recur $rule): array
    {
        $parts = [];
        foreach ($rule->getParts() as $name => $value) {
            // The order of a list like BYDAY=MO,WE does not matter.
            $values = (array) $value;
            sort($values);
            $parts[$name] = implode(',', $values);
        }
        // INTERVAL=1 is the default, so it does not matter if it is written.
        if (isset($parts['INTERVAL']) && '1' === $parts['INTERVAL']) {
            unset($parts['INTERVAL']);
        }
        ksort($parts);

        return $parts;
    }

    /**
     * Returns how the series ends: after a COUNT or at an UNTIL date. Returns
     * null if the series has no end.
     *
     * @param array<string, string> $parts
     */
    protected function getRuleEnd(array $parts): ?array
    {
        if (isset($parts['COUNT'])) {
            return ['type' => 'COUNT', 'value' => (int) $parts['COUNT']];
        }
        if (isset($parts['UNTIL'])) {
            return ['type' => 'UNTIL', 'value' => VObject\DateTimeParser::parse($parts['UNTIL'])->getTimestamp()];
        }

        return null;
    }

    /**
     * Checks if a new exception for one occurrence of a recurring event has a
     * different time than the occurrence it replaces.
     */
    protected function isMovedOccurrence(VEvent $master, VEvent $occurrence): bool
    {
        // The original occurrence starts at the RECURRENCE-ID and is as long
        // as the main event.
        $originalStart = $occurrence->{'RECURRENCE-ID'}->getDateTime();
        $originalEnd = $this->getEnd($master, $originalStart);

        return $this->getStartAndEnd($occurrence) !== [$originalStart->getTimestamp(), $originalEnd->getTimestamp()];
    }

    /**
     * Returns the start and end of an event as timestamps.
     *
     * We compare points in time, so the same time written in another time
     * zone does not count as a change.
     *
     * @return array{0: int, 1: int}
     */
    protected function getStartAndEnd(VEvent $event): array
    {
        $start = $event->DTSTART->getDateTime();
        if (isset($event->DTEND)) {
            $end = $event->DTEND->getDateTime();
        } else {
            $end = $this->getEnd($event, $start);
        }

        return [$start->getTimestamp(), $end->getTimestamp()];
    }

    /**
     * Returns when an event, or one of its occurrences, ends if it starts at
     * $start.
     *
     * This works the same way as VObject\Recur\EventIterator, so that we get
     * the same times for occurrences that it creates.
     */
    protected function getEnd(VEvent $event, \DateTimeImmutable $start): \DateTimeImmutable
    {
        if (isset($event->DTEND)) {
            $length = $event->DTEND->getDateTime()->getTimestamp() - $event->DTSTART->getDateTime()->getTimestamp();

            // modify() keeps the time of day when the clocks change in
            // between. Adding the seconds to the timestamp would not.
            return $start->modify('+'.$length.' seconds');
        }
        if (isset($event->DURATION)) {
            return $start->add($event->DURATION->getDateInterval());
        }

        // Without DTEND or DURATION, an event with a time ends when it starts,
        // and an all-day event lasts one day (RFC 5545, Section 3.6.1).
        return $event->DTSTART->hasTime() ? $start : $start->modify('+1 day');
    }

    /**
     * Returns all dates of a property like RDATE or EXDATE as timestamps.
     *
     * For an RDATE with a period, we use the start of the period.
     *
     * @return list<int>
     */
    protected function getTimestamps(VEvent $event, string $name): array
    {
        $timestamps = [];
        foreach ($event->select($name) as $property) {
            if (!$property instanceof VObject\Property\ICalendar\Period) {
                foreach ($property->getDateTimes() as $dateTime) {
                    $timestamps[] = $dateTime->getTimestamp();
                }
                continue;
            }

            // A period looks like start/end. We only need the start.
            if (isset($property['TZID'])) {
                $timeZone = VObject\TimeZoneUtil::getTimeZone((string) $property['TZID'], $event->root);
            } else {
                $timeZone = $event->DTSTART->getDateTime()->getTimezone();
            }
            foreach ($property->getParts() as $period) {
                list($start) = explode('/', $period);
                $timestamps[] = VObject\DateTimeParser::parse($start, $timeZone)->getTimestamp();
            }
        }

        return $timestamps;
    }

    /**
     * Returns a list of addresses that are associated with a principal.
     *
     * @return list<string>
     */
    protected function getAddressesForPrincipal(string $principal): array
    {
        $CUAS = '{'.self::NS_CALDAV.'}calendar-user-address-set';

        $properties = $this->server->getProperties(
            $principal,
            [$CUAS]
        );

        // If we can't find this information, we'll stop processing
        if (!isset($properties[$CUAS])) {
            return [];
        }

        $addresses = $properties[$CUAS]->getHrefs();

        return $addresses;
    }

    /**
     * This method handles POST requests to the schedule-outbox.
     *
     * Currently, two types of requests are supported:
     *   * FREEBUSY requests from RFC 6638
     *   * Simple iTIP messages from draft-desruisseaux-caldav-sched-04
     *
     * The latter is from an expired early draft of the CalDAV scheduling
     * extensions, but iCal depends on a feature from that spec, so we
     * implement it.
     */
    public function outboxRequest(IOutbox $outboxNode, RequestInterface $request, ResponseInterface $response): void
    {
        $outboxPath = $request->getPath();

        // Parsing the request body
        try {
            $vObject = Reader::read($request->getBody());
        } catch (VObject\ParseException $e) {
            throw new BadRequest('The request body must be a valid iCalendar object. Parse error: '.$e->getMessage());
        }

        // The incoming iCalendar object must have a METHOD property, and a
        // component. The combination of both determines what type of request
        // this is.
        $componentType = null;
        foreach ($vObject->getComponents() as $component) {
            if ('VTIMEZONE' !== $component->name) {
                $componentType = $component->name;
                break;
            }
        }
        if (is_null($componentType)) {
            throw new BadRequest('We expected at least one VTODO, VJOURNAL, VFREEBUSY or VEVENT component');
        }

        // Validating the METHOD
        $method = strtoupper((string) $vObject->METHOD);
        if (!$method) {
            throw new BadRequest('A METHOD property must be specified in iTIP messages');
        }

        // So we support one type of request:
        //
        // REQUEST with a VFREEBUSY component

        $acl = $this->server->getPlugin('acl');

        if ('VFREEBUSY' === $componentType && 'REQUEST' === $method) {
            $acl && $acl->checkPrivileges($outboxPath, '{'.self::NS_CALDAV.'}schedule-send-freebusy');
            $this->handleFreeBusyRequest($outboxNode, $vObject, $request, $response);

            // Destroy circular references so PHP can GC the object.
            $vObject->destroy();
            unset($vObject);
        } else {
            throw new NotImplemented('We only support VFREEBUSY (REQUEST) on this endpoint');
        }
    }

    /**
     * This method is responsible for parsing a free-busy query request and
     * returning its result in $response.
     */
    protected function handleFreeBusyRequest(IOutbox $outbox, VObject\Component $vObject, RequestInterface $request, ResponseInterface $response): void
    {
        $vFreeBusy = $vObject->VFREEBUSY;
        $organizer = $vFreeBusy->ORGANIZER;

        $organizer = (string) $organizer;

        // Validating if the organizer matches the owner of the inbox.
        $owner = $outbox->getOwner();

        $caldavNS = '{'.self::NS_CALDAV.'}';

        $uas = $caldavNS.'calendar-user-address-set';
        $props = $this->server->getProperties($owner, [$uas]);

        if (empty($props[$uas]) || !in_array($organizer, $props[$uas]->getHrefs())) {
            throw new Forbidden('The organizer in the request did not match any of the addresses for the owner of this inbox');
        }

        if (!isset($vFreeBusy->ATTENDEE)) {
            throw new BadRequest('You must at least specify 1 attendee');
        }

        $attendees = [];
        foreach ($vFreeBusy->ATTENDEE as $attendee) {
            $attendees[] = (string) $attendee;
        }

        if (!isset($vFreeBusy->DTSTART) || !isset($vFreeBusy->DTEND)) {
            throw new BadRequest('DTSTART and DTEND must both be specified');
        }

        $startRange = $vFreeBusy->DTSTART->getDateTime();
        $endRange = $vFreeBusy->DTEND->getDateTime();

        $results = [];
        foreach ($attendees as $attendee) {
            $results[] = $this->getFreeBusyForEmail($attendee, $startRange, $endRange, $vObject);
        }

        $dom = new \DOMDocument('1.0', 'utf-8');
        $dom->formatOutput = true;
        $scheduleResponse = $dom->createElement('cal:schedule-response');
        foreach ($this->server->xml->namespaceMap as $namespace => $prefix) {
            $scheduleResponse->setAttribute('xmlns:'.$prefix, $namespace);
        }
        $dom->appendChild($scheduleResponse);

        foreach ($results as $result) {
            $xresponse = $dom->createElement('cal:response');

            $recipient = $dom->createElement('cal:recipient');
            $recipientHref = $dom->createElement('d:href');

            $recipientHref->appendChild($dom->createTextNode($result['href']));
            $recipient->appendChild($recipientHref);
            $xresponse->appendChild($recipient);

            $reqStatus = $dom->createElement('cal:request-status');
            $reqStatus->appendChild($dom->createTextNode($result['request-status']));
            $xresponse->appendChild($reqStatus);

            if (isset($result['calendar-data'])) {
                $calendardata = $dom->createElement('cal:calendar-data');
                $calendardata->appendChild($dom->createTextNode(str_replace("\r\n", "\n", $result['calendar-data']->serialize())));
                $xresponse->appendChild($calendardata);
            }
            $scheduleResponse->appendChild($xresponse);
        }

        $response->setStatus(200);
        $response->setHeader('Content-Type', 'application/xml');
        $response->setBody($dom->saveXML());
    }

    /**
     * Returns free-busy information for a specific address. The returned
     * data is an array containing the following properties:.
     *
     * calendar-data : A VFREEBUSY VObject
     * request-status : an iTip status code.
     * href: The principal's email address, as requested
     *
     * The following request status codes may be returned:
     *   * 2.0;description
     *   * 3.7;description
     *
     * @param string $email address
     *
     * @return array{calendar-data?: VObject\Component, request-status: string, href: string}
     */
    protected function getFreeBusyForEmail(string $email, \DateTimeInterface $start, \DateTimeInterface $end, VObject\Component $request): array
    {
        $caldavNS = '{'.self::NS_CALDAV.'}';

        $aclPlugin = $this->server->getPlugin('acl');
        if ('mailto:' === substr($email, 0, 7)) {
            $email = substr($email, 7);
        }

        $result = $aclPlugin->principalSearch(
            ['{http://sabredav.org/ns}email-address' => $email],
            [
                '{DAV:}principal-URL',
                $caldavNS.'calendar-home-set',
                $caldavNS.'schedule-inbox-URL',
                '{http://sabredav.org/ns}email-address',
            ]
        );

        if (!count($result)) {
            return [
                'request-status' => '3.7;Could not find principal',
                'href' => 'mailto:'.$email,
            ];
        }

        if (!isset($result[0][200][$caldavNS.'calendar-home-set'])) {
            return [
                'request-status' => '3.7;No calendar-home-set property found',
                'href' => 'mailto:'.$email,
            ];
        }
        if (!isset($result[0][200][$caldavNS.'schedule-inbox-URL'])) {
            return [
                'request-status' => '3.7;No schedule-inbox-URL property found',
                'href' => 'mailto:'.$email,
            ];
        }
        $homeSet = $result[0][200][$caldavNS.'calendar-home-set']->getHref();
        $inboxUrl = $result[0][200][$caldavNS.'schedule-inbox-URL']->getHref();

        // Do we have permission?
        $aclPlugin->checkPrivileges($inboxUrl, $caldavNS.'schedule-query-freebusy');

        // Grabbing the calendar list
        $objects = [];
        $calendarTimeZone = new \DateTimeZone('UTC');

        foreach ($this->server->tree->getNodeForPath($homeSet)->getChildren() as $node) {
            if (!$node instanceof ICalendar) {
                continue;
            }

            $sct = $caldavNS.'schedule-calendar-transp';
            $ctz = $caldavNS.'calendar-timezone';
            $props = $node->getProperties([$sct, $ctz]);

            if (isset($props[$sct]) && ScheduleCalendarTransp::TRANSPARENT == $props[$sct]->getValue()) {
                // If a calendar is marked as 'transparent', it means we must
                // ignore it for free-busy purposes.
                continue;
            }

            if (isset($props[$ctz])) {
                $vtimezoneObj = Reader::read($props[$ctz]);
                $calendarTimeZone = $vtimezoneObj->VTIMEZONE->getTimeZone();

                // Destroy circular references so PHP can garbage collect the object.
                $vtimezoneObj->destroy();
            }

            // Getting the list of object uris within the time-range
            $urls = $node->calendarQuery([
                'name' => 'VCALENDAR',
                'comp-filters' => [
                    [
                        'name' => 'VEVENT',
                        'comp-filters' => [],
                        'prop-filters' => [],
                        'is-not-defined' => false,
                        'time-range' => [
                            'start' => $start,
                            'end' => $end,
                        ],
                    ],
                ],
                'prop-filters' => [],
                'is-not-defined' => false,
                'time-range' => null,
            ]);

            $calObjects = array_map(function ($url) use ($node) {
                $obj = $node->getChild($url)->get();

                return $obj;
            }, $urls);

            $objects = array_merge($objects, $calObjects);
        }

        $inboxProps = $this->server->getProperties(
            $inboxUrl,
            $caldavNS.'calendar-availability'
        );

        $vcalendar = new VCalendar();
        $vcalendar->METHOD = 'REPLY';

        $generator = new VObject\FreeBusyGenerator();
        $generator->setObjects($objects);
        $generator->setTimeRange($start, $end);
        $generator->setBaseObject($vcalendar);
        $generator->setTimeZone($calendarTimeZone);

        if ($inboxProps) {
            $generator->setVAvailability(
                Reader::read(
                    $inboxProps[$caldavNS.'calendar-availability']
                )
            );
        }

        $result = $generator->getResult();

        $vcalendar->VFREEBUSY->ATTENDEE = 'mailto:'.$email;
        $vcalendar->VFREEBUSY->UID = (string) $request->VFREEBUSY->UID;
        $vcalendar->VFREEBUSY->ORGANIZER = clone $request->VFREEBUSY->ORGANIZER;

        return [
            'calendar-data' => $result,
            'request-status' => '2.0;Success',
            'href' => 'mailto:'.$email,
        ];
    }

    /**
     * This method checks the 'Schedule-Reply' header
     * and returns false if it's 'F', otherwise true.
     */
    protected function scheduleReply(RequestInterface $request): bool
    {
        $scheduleReply = $request->getHeader('Schedule-Reply');

        return 'F' !== $scheduleReply;
    }

    /**
     * Returns a bunch of meta-data about the plugin.
     *
     * Providing this information is optional, and is mainly displayed by the
     * Browser plugin.
     *
     * The description key in the returned array may contain html and will not
     * be sanitized.
     */
    public function getPluginInfo(): array
    {
        return [
            'name' => $this->getPluginName(),
            'description' => 'Adds calendar-auto-schedule, as defined in rfc6638',
            'link' => 'http://sabre.io/dav/scheduling/',
        ];
    }

    /**
     * Returns an instance of the iTip\Broker.
     */
    protected function createITipBroker(): Broker
    {
        return new Broker();
    }
}
