<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Subscription\Service\Provider;

use PhpList\Core\Domain\Messaging\Message\CampaignProcessor\CampaignProcessorMessageInterface;
use PhpList\Core\Domain\Messaging\Message\CampaignProcessor\TestCampaignProcessorMessage;
use PhpList\Core\Domain\Messaging\Model\Message;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Repository\SubscriberListRepository;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;

class SubscriberProvider
{
    private SubscriberRepository $subscriberRepository;
    private SubscriberListRepository $subscriberListRepository;

    public function __construct(
        SubscriberRepository $subscriberRepository,
        SubscriberListRepository $subscriberListRepository,
    ) {
        $this->subscriberRepository = $subscriberRepository;
        $this->subscriberListRepository = $subscriberListRepository;
    }

    /**
     * Get subscribers for a message
     *
     * @param CampaignProcessorMessageInterface $data
     * @param Message $campaign
     * @param int[] $excludeListIds List IDs whose members should be suppressed from the send,
     *                              regardless of their confirmed/disabled status.
     * @return Subscriber[] Array of subscribers
     */
    public function getSubscribersForMessageOrLists(
        CampaignProcessorMessageInterface $data,
        Message $campaign,
        array $excludeListIds = [],
    ): array {
        if ($data instanceof TestCampaignProcessorMessage) {
            return $this->subscriberRepository->getByEmails($data->getSubscriberEmails());
        }

        $subscribers = $this->getSendableSubscribersByListMembership($data, $campaign);

        foreach ($this->getExcludedSubscribers($excludeListIds) as $excluded) {
            unset($subscribers[$excluded->getEmail()]);
        }

        return array_values($subscribers);
    }

    /**
     * Same recipients and order as getSubscribersForMessageOrLists(), but only their ids, resolved from plain
     * rows. Callers hydrate the subscribers in small batches, so memory stays flat however large the campaign.
     *
     * @param int[] $excludeListIds
     * @return int[]
     */
    public function getSubscriberIdsForMessageOrLists(
        CampaignProcessorMessageInterface $data,
        Message $campaign,
        array $excludeListIds = [],
    ): array {
        if ($data instanceof TestCampaignProcessorMessage) {
            return array_map(
                static fn(Subscriber $subscriber): int => $subscriber->getId(),
                $this->subscriberRepository->getByEmails($data->getSubscriberEmails())
            );
        }

        if (count($data->getListIds()) > 0) {
            $listIds = $data->getListIds();
        } else {
            $listIds = $this->subscriberListRepository->getListIdsByMessage($campaign);
        }

        // keyed by email, so a subscriber on several lists is sent once
        $idsByEmail = [];
        foreach ($listIds as $listId) {
            foreach ($this->subscriberRepository->getSendableSubscriberIdentitiesBySubscribedListId($listId) as $row) {
                $idsByEmail[$row['email']] = $row['id'];
            }
        }

        foreach ($this->subscriberRepository->getEmailsBySubscribedListIds($excludeListIds) as $email) {
            unset($idsByEmail[$email]);
        }

        return array_values($idsByEmail);
    }

    /**
     * Resolves the campaign's sendable recipients by list membership (confirmed, not disabled),
     * before any list-based exclusion is applied. Used to determine which excluded subscribers
     * are actually campaign recipients, so exclusion records aren't created for non-recipients.
     *
     * @return array<string, Subscriber> Subscribers keyed by email
     */
    public function getSendableSubscribersForMessageOrLists(
        CampaignProcessorMessageInterface $data,
        Message $campaign,
    ): array {
        if ($data instanceof TestCampaignProcessorMessage) {
            $subscribers = [];
            foreach ($this->subscriberRepository->getByEmails($data->getSubscriberEmails()) as $subscriber) {
                $subscribers[$subscriber->getEmail()] = $subscriber;
            }

            return $subscribers;
        }

        return $this->getSendableSubscribersByListMembership($data, $campaign);
    }

    /**
     * @return array<string, Subscriber> Subscribers keyed by email
     */
    private function getSendableSubscribersByListMembership(
        CampaignProcessorMessageInterface $data,
        Message $campaign,
    ): array {
        if (count($data->getListIds()) > 0) {
            $listIds = $data->getListIds();
        } else {
            $listIds = $this->subscriberListRepository->getListIdsByMessage($campaign);
        }

        $subscribers = [];
        foreach ($listIds as $listId) {
            $listSubscribers = $this->subscriberRepository->getSendableSubscribersBySubscribedListId($listId);
            foreach ($listSubscribers as $subscriber) {
                $subscribers[$subscriber->getEmail()] = $subscriber;
            }
        }

        return $subscribers;
    }

    /**
     * Resolves the subscribers on the given exclude-lists, regardless of confirmed/disabled
     * status - membership alone is enough to suppress a send.
     *
     * @param int[] $excludeListIds
     * @return Subscriber[]
     */
    public function getExcludedSubscribers(array $excludeListIds): array
    {
        if ($excludeListIds === []) {
            return [];
        }

        return $this->subscriberRepository->getSubscribersBySubscribedListIds($excludeListIds);
    }
}
