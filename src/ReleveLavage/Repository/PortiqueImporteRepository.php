<?php

namespace App\ReleveLavage\Repository;

use App\Organisation\Entity\Centre;
use App\ReleveLavage\Entity\PortiqueImporte;
use App\ReleveLavage\Entity\ReleveJournalier;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<PortiqueImporte>
 */
class PortiqueImporteRepository extends ServiceEntityRepository
{
    public const array LAVAGES = ['DEPERL', 'INTEGRAL', 'LUMINA', 'LUXURY', 'MINI', 'PRELAV'];

    private const array PAIEMENTS = [
        'cb' => 'COALESCE(p.payeCB, 0)',
        'especes' => 'COALESCE(p.payePieces, 0) + COALESCE(p.payeBillets, 0)',
        'jetons' => '(COALESCE(p.payeJetons1, 0) + COALESCE(p.payeJetons2, 0)) / 2.0',
    ];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, PortiqueImporte::class);
    }

    /** @return list<array{date: \DateTimeImmutable, revenueCents: int}> */
    public function sumRevenueByDate(
        Centre $station,
        \DateTimeImmutable $from,
        \DateTimeImmutable $until,
    ): array {
        $savedReports = $this->getEntityManager()->createQueryBuilder()
            ->select('r.id')
            ->from(ReleveJournalier::class, 'r')
            ->where('r.centre = :station AND r.dateReleve = p.date');

        $rows = $this->createQueryBuilder('p')
            ->select('p.date AS date')
            ->addSelect('SUM(COALESCE(p.payeCB, 0) + COALESCE(p.payePieces, 0) + COALESCE(p.payeBillets, 0)) AS revenue')
            ->where('p.centre = :station')
            ->andWhere('p.date >= :from AND p.date < :until')
            ->andWhere('p.numPortique IS NOT NULL')
            ->andWhere('NOT EXISTS ('.$savedReports->getDQL().')')
            ->setParameter('station', $station)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('until', $until, Types::DATE_IMMUTABLE)
            ->groupBy('p.date')
            ->getQuery()
            ->getArrayResult();

        return array_map(static fn (array $row): array => [
            'date' => $row['date'],
            'revenueCents' => (int) round((float) $row['revenue'] * 100),
        ], $rows);
    }

    /**
     * @return array<int, array{
     *     cb: string,
     *     especes: string,
     *     jetons: int,
     *     totalCb: string,
     *     totalEspeces: string,
     *     totalJetons: int
     * }>
     * @throws Exception
     */
    public function aggregateByPortiqueForStationAndDate(
        Centre             $station,
        \DateTimeImmutable $date,
    ): array
    {
        $query = $this->createQueryBuilder('p')
            ->select('p.numPortique AS numero')
            ->andWhere('p.centre = :station')
            ->andWhere('p.date = :date')
            ->andWhere('p.numPortique IS NOT NULL')
            ->setParameter('station', $station)
            ->setParameter('date', $date, Types::DATE_IMMUTABLE)
            ->setParameter('servicesVendus', self::LAVAGES)
            ->groupBy('p.numPortique')
            ->orderBy('p.numPortique', 'ASC');

        foreach (self::PAIEMENTS as $field => $amount) {
            $query
                ->addSelect("SUM(CASE WHEN UPPER(TRIM(p.serviceVendu)) IN (:servicesVendus) THEN ($amount) ELSE 0 END) AS $field")
                ->addSelect("SUM($amount) AS total".ucfirst($field));
        }

        $rows = $query
            ->getQuery()
            ->getArrayResult();

        $importsByPortique = [];

        foreach ($rows as $row) {
            $numero = (int)$row['numero'];

            $importsByPortique[$numero] = [
                'cb' => (string)$row['cb'],
                'especes' => (string)$row['especes'],
                'jetons' => (int)$row['jetons'],
                'totalCb' => (string)$row['totalCb'],
                'totalEspeces' => (string)$row['totalEspeces'],
                'totalJetons' => (int)$row['totalJetons'],
            ];
        }

        return $importsByPortique;
    }

    /** @return list<array{date: \DateTimeImmutable, numero: int, service: ?string, cb: string, especes: string, jetons: int}> */
    public function aggregateByService(Centre $station, \DateTimeImmutable $from, \DateTimeImmutable $until): array
    {
        $query = $this->createQueryBuilder('p')
            ->select('p.date AS date', 'p.numPortique AS numero', 'UPPER(TRIM(p.serviceVendu)) AS service')
            ->where('p.centre = :station')
            ->andWhere('p.date >= :from AND p.date < :until')
            ->andWhere('p.numPortique IS NOT NULL')
            ->setParameter('station', $station)
            ->setParameter('from', $from, Types::DATE_IMMUTABLE)
            ->setParameter('until', $until, Types::DATE_IMMUTABLE)
            ->groupBy('p.date', 'p.numPortique', 'service');

        foreach (self::PAIEMENTS as $field => $amount) {
            $query->addSelect("SUM($amount) AS $field");
        }

        return array_map(static fn (array $row): array => [
            'date' => $row['date'],
            'numero' => (int) $row['numero'],
            'service' => $row['service'],
            'cb' => number_format((float) $row['cb'], 2, '.', ''),
            'especes' => number_format((float) $row['especes'], 2, '.', ''),
            'jetons' => (int) $row['jetons'],
        ], $query->getQuery()->getArrayResult());
    }
}
