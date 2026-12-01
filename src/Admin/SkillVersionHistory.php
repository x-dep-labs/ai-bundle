<?php

declare(strict_types=1);

namespace XDep\AiBundle\Admin;

use Doctrine\ORM\EntityManagerInterface;
use XDep\AiBundle\Entity\ChangeRecord;
use XDep\AiBundle\Entity\SkillSettings;
use XDep\AiBundle\State\AiSwitch;

/** @internal */
final readonly class SkillVersionHistory
{
    public const int PAGE_SIZE = 10;

    public function __construct(private EntityManagerInterface $em)
    {
    }

    /** @return list<SkillSettings> */
    public function list(string $skill, int $page, int $through): array
    {
        return $this->em->createQueryBuilder()
            ->select('s')->from(SkillSettings::class, 's')
            ->where('s.skill = :skill AND s.version <= :through')
            ->setParameter('skill', $skill)->setParameter('through', $through)
            ->orderBy('s.version', 'DESC')
            ->setFirstResult(($page - 1) * self::PAGE_SIZE)
            ->setMaxResults(self::PAGE_SIZE + 1)
            ->getQuery()->getResult();
    }

    /**
     * @return array{
     *     record: SkillSettings,
     *     reason: string|null,
     *     previous: SkillSettings|null,
     *     values: array{limits: array<array-key, mixed>, protection: array<array-key, mixed>},
     *     previous_values: array{limits: array<array-key, mixed>, protection: array<array-key, mixed>}
     * }|null
     */
    public function detail(string $skill, int $version): ?array
    {
        $record = $this->em->getRepository(SkillSettings::class)->findOneBy(['skill' => $skill, 'version' => $version]);
        if (null === $record) {
            return null;
        }

        $previous = $this->em->createQueryBuilder()
            ->select('s')->from(SkillSettings::class, 's')
            ->where('s.skill = :skill AND s.version < :version')
            ->setParameter('skill', $skill)->setParameter('version', $version)
            ->orderBy('s.version', 'DESC')->setMaxResults(1)
            ->getQuery()->getOneOrNullResult();

        return [
            'record' => $record,
            'reason' => $this->reason($skill, $version),
            'previous' => $previous,
            'values' => self::storedValues($record),
            'previous_values' => self::storedValues($previous),
        ];
    }

    private function reason(string $skill, int $version): ?string
    {
        $prefix = \sprintf('Версия %d: ', $version);
        $scope = AiSwitch::skillScope($skill);
        $changes = $this->em->createQueryBuilder()
            ->select('c.scope', 'c.action', 'c.reason')->from(ChangeRecord::class, 'c')
            ->where('c.scope = :scope AND c.action = :action AND c.reason LIKE :reason')
            ->setParameter('scope', $scope)->setParameter('action', ChangeRecord::SETTINGS)->setParameter('reason', $prefix.'%')
            ->orderBy('c.id', 'DESC')
            ->getQuery()->getArrayResult();

        foreach ($changes as $change) {
            if ($scope === $change['scope'] && ChangeRecord::SETTINGS === $change['action'] && str_starts_with($change['reason'], $prefix)) {
                $reason = trim(substr($change['reason'], \strlen($prefix)));
                if ('' !== $reason) {
                    return $reason;
                }
            }
        }

        return null;
    }

    /** @return array{limits: array<array-key, mixed>, protection: array<array-key, mixed>} */
    private static function storedValues(?SkillSettings $record): array
    {
        return [
            'limits' => self::decode($record?->limits),
            'protection' => self::decode($record?->protection),
        ];
    }

    /** @return array<array-key, mixed> */
    private static function decode(?string $json): array
    {
        $values = null === $json ? null : json_decode($json, true);

        return \is_array($values) ? array_filter($values, static fn (mixed $value): bool => \is_int($value) || \is_float($value) || \is_string($value)) : [];
    }
}
