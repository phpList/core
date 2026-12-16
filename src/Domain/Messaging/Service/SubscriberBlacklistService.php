<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberBlacklistManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberHistoryManager;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;

class SubscriberBlacklistService
{
    private EntityManagerInterface $entityManager;
    private SubscriberBlacklistManager $blacklistManager;
    private SubscriberHistoryManager $historyManager;
    private RequestStack $requestStack;
    private TranslatorInterface $translator;

    public function __construct(
        EntityManagerInterface $entityManager,
        SubscriberBlacklistManager $blacklistManager,
        SubscriberHistoryManager $historyManager,
        RequestStack $requestStack,
        TranslatorInterface $translator,
    ) {
        $this->entityManager = $entityManager;
        $this->blacklistManager = $blacklistManager;
        $this->historyManager = $historyManager;
        $this->requestStack = $requestStack;
        $this->translator = $translator;
    }

    /**
     * @SuppressWarnings("PHPMD.Superglobals")
     */
    public function blacklist(Subscriber $subscriber, string $reason): void
    {
        // flag and blacklist entry are persisted together
        $subscriber->setBlacklisted(true);
        $userBlacklist = $this->blacklistManager->addEmailToBlacklist($subscriber->getEmail(), $reason);
        $this->entityManager->flush();

        // CLI runs (bounce processing, commands) have no request: only skip the request data, not the rest
        $request = $this->requestStack->getCurrentRequest();
        if ($request !== null) {
            foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR'] as $item) {
                if ($request->server->get($item)) {
                    $this->blacklistManager->addBlacklistData(
                        userBlacklist: $userBlacklist,
                        name: $item,
                        data: $request->server->get($item)
                    );
                    $this->entityManager->flush();
                }
            }
        }

        $this->historyManager->addHistory(
            subscriber: $subscriber,
            message: 'Added to blacklist',
            details: $this->translator->trans('Added to blacklist for reason %reason%', ['%reason%' => $reason])
        );

        if (isset($GLOBALS['plugins']) && is_array($GLOBALS['plugins'])) {
            foreach ($GLOBALS['plugins'] as $plugin) {
                if (method_exists($plugin, 'blacklistEmail')) {
                    $plugin->blacklistEmail($subscriber->getEmail(), $reason);
                }
            }
        }
    }
}
