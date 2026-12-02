<?php

declare(strict_types=1);

namespace Pushword\Newsletter\Admin;

use Doctrine\ORM\EntityManagerInterface;
use Pushword\Newsletter\Entity\Campaign;
use Pushword\Newsletter\Entity\CampaignRecipient;
use Pushword\Newsletter\Entity\SmsSend;
use Pushword\Newsletter\Enum\RecipientState;
use Pushword\Newsletter\Enum\SmsState;

final readonly class CampaignDeliveryProgress
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    /**
     * @param list<int> $ids
     *
     * @return array<int, array<string, array{total: int, done: int, details: array<string, int>}>>
     */
    public function forCampaigns(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }

        $progress = [];
        // Keep the campaign's frozen email totals even if contact deletion removes recipient rows.
        /** @var list<array{id: int, recipientCount: int, sentCount: int, failedCount: int, bounceCount: int, pendingCount: int|string, skippedCount: int|string}> $emails */
        $emails = $this->em->createQueryBuilder()
            ->select('c.id, c.recipientCount, c.sentCount, c.failedCount, c.bounceCount')
            ->addSelect('SUM(CASE WHEN r.state = :pending THEN 1 ELSE 0 END) AS pendingCount')
            ->addSelect('SUM(CASE WHEN r.state = :skipped THEN 1 ELSE 0 END) AS skippedCount')
            ->from(Campaign::class, 'c')->leftJoin(CampaignRecipient::class, 'r', 'ON', 'r.campaign = c')
            ->where('c.id IN (:ids) AND c.recipientCount > 0')
            ->groupBy('c.id, c.recipientCount, c.sentCount, c.failedCount, c.bounceCount')
            ->setParameter('ids', $ids)->setParameter('pending', RecipientState::Pending)->setParameter('skipped', RecipientState::Skipped)
            ->getQuery()->getArrayResult();
        foreach ($emails as $row) {
            $progress[$row['id']]['email'] = [
                'total' => $row['recipientCount'],
                'done' => $row['sentCount'],
                'details' => ['bounced' => $row['bounceCount'], 'queued' => (int) $row['pendingCount'], 'failed' => $row['failedCount'], 'excluded' => (int) $row['skippedCount']],
            ];
        }

        /** @var list<array{campaignId: int, state: SmsState, total: int|string}> $sms */
        $sms = $this->em->createQueryBuilder()
            ->select('IDENTITY(s.campaign) AS campaignId, s.state, COUNT(s.id) AS total')
            ->from(SmsSend::class, 's')->where('s.campaign IN (:ids) AND s.isTest = false')
            ->groupBy('s.campaign, s.state')->setParameter('ids', $ids)->getQuery()->getArrayResult();
        foreach ($sms as $row) {
            $counts = $progress[$row['campaignId']]['sms'] ?? ['total' => 0, 'done' => 0, 'details' => []];
            $count = (int) $row['total'];
            $counts['total'] += $count;
            match ($row['state']) {
                SmsState::Delivered => $counts['done'] = $count,
                SmsState::Pending => $counts['details']['queued'] = $count,
                SmsState::Accepted => $counts['details']['accepted'] = $count,
                SmsState::Sent => $counts['details']['unconfirmed'] = $count,
                SmsState::Failed => $counts['details']['failed'] = $count,
                SmsState::Skipped => $counts['details']['excluded'] = $count,
            };
            $progress[$row['campaignId']]['sms'] = $counts;
        }

        return $progress;
    }
}
