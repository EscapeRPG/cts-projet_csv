<?php

namespace App\Tests\Integration\Import;

use App\Organisation\Entity\Centre;
use App\Organisation\Entity\EquipementStation;
use App\Organisation\Enum\CategorieEquipement;
use App\Import\Entity\ImportedFiles;
use App\ReleveLavage\Entity\PortiqueImporte;
use App\ReleveLavage\Entity\ReleveEquipement;
use App\ReleveLavage\Entity\ReleveJournalier;
use App\ReleveLavage\Entity\RelevePrestation;
use App\ReleveLavage\Entity\ReleveProduit;
use App\ReleveLavage\Form\CreateReleveJournalierType;
use App\Organisation\Entity\Reseau;
use App\Organisation\Enum\TypeCentre;
use App\Import\Csv\CsvReader;
use App\Import\Repository\ImportedFilesRepository;
use App\ReleveLavage\Repository\PortiqueImporteRepository;
use App\ReleveLavage\Repository\ReleveEquipementRepository;
use App\ReleveLavage\Repository\ReleveJournalierRepository;
use App\ReleveLavage\Repository\RelevePrestationRepository;
use App\ReleveLavage\Repository\ReleveProduitRepository;
use App\ReleveLavage\Service\ReleveJournalierInitializer;
use App\ReleveLavage\Service\ReleveJournalierMapper;
use App\ReleveLavage\Service\ReleveRevenueCalculator;
use App\ReleveLavage\Service\ReleveTotalsCalculator;
use App\ReleveLavage\Service\ConsultationLavage;
use App\ReleveLavage\Service\RelevePeriodSummary;
use App\ReleveLavage\Service\VentilationLavages;
use App\Import\Service\ImportAstikotoFileService;
use App\Utilisateur\Entity\User;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Form\Forms;

final class ImportAstikotoTest extends TestCase
{
    public function testEmptyRecordsAreSkippedButMissingDatesAreRejected(): void
    {
        foreach ([
            ["Export\nDate;Paye total;Mode\n06/03/2026;20;CB\n\n;;\n", null],
            ["Export\nDate;Paye total;Mode\n06/03/2026;20;CB\n\xA0;\xA0;\xA0\n", null],
            ["Export\nDate;Paye total;Mode\n;20;CB\n", 'Date absente'],
            ["Export\nAutre;Paye total;Mode\n06/03/2026;20;CB\n", 'Colonne « Date » introuvable'],
        ] as [$contents, $expectedError]) {
            $em = $this->entityManager();
            $service = new ImportAstikotoFileService($em, new CsvReader());
            $reseau = (new Reseau())->setNom('astikoto');
            (new \ReflectionProperty(Reseau::class, 'id'))->setValue($reseau, 1);
            $path = tempnam(sys_get_temp_dir(), 'astikoto');
            file_put_contents($path, $contents);
            try {
                try {
                    $count = $service->importFromFileForCentre(
                        new UploadedFile($path, 'St herblain Portique 1 1 du 2026-01-01 au 2026-03-06-1.csv', 'text/plain', null, true),
                        $reseau,
                        $this->centre(1),
                    );
                    self::assertNull($expectedError);
                    self::assertSame(1, $count);
                    self::assertEquals(1, $em->getConnection()->fetchOne('SELECT num_portique FROM portique_importe'));
                } catch (\RuntimeException $exception) {
                    self::assertNotNull($expectedError);
                    self::assertStringContainsString($expectedError, $exception->getMessage());
                    self::assertEquals(0, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM portique_importe'));
                    self::assertEquals(0, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM imported_files'));
                }
            } finally {
                unlink($path);
                $em->getConnection()->close();
            }
        }
    }

    public function testCashAggregationIncludesBillsOrCoinsWhenTheOtherAmountIsNull(): void
    {
        $em = $this->entityManager();
        foreach ([[4, null, '20.00'], [5, '3.50', null], [6, '2.50', '10.00'], [7, null, null]] as [$numero, $pieces, $billets]) {
            $em->getConnection()->insert('portique_importe', [
                'centre_id' => 45, 'date' => '2026-03-06', 'num_portique' => $numero,
                'paye_pieces' => $pieces, 'paye_billets' => $billets,
                'paye_total' => 0, 'mode' => 'ESPECES', 'service_vendu' => 'MINI',
            ]);
        }
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $repository = new PortiqueImporteRepository($registry);
        $totals = $repository->aggregateByPortiqueForStationAndDate($this->centre(45), new \DateTimeImmutable('2026-03-06'));
        self::assertCount(4, $totals);
        foreach ([4 => 20, 5 => 3.5, 6 => 12.5, 7 => 0] as $numero => $expected) {
            self::assertEquals($expected, $totals[$numero]['especes']);
        }
        self::assertSame([], $repository->aggregateByPortiqueForStationAndDate($this->centre(46), new \DateTimeImmutable('2026-03-06')));
        self::assertSame([], $repository->aggregateByPortiqueForStationAndDate($this->centre(45), new \DateTimeImmutable('2026-03-07')));
        $em->getConnection()->close();
    }

    public function testDailyReportPrefillsTheCombinedBorneTotalAndSubtractsPortiqueSales(): void
    {
        $em = $this->entityManager();
        foreach ([
            [4, 'MINI', '12.50', '0.00', '2.00'],
            [4, ' lumina ', '0.00', '5.00', '0.00'],
            [4, 'RECHARGE', '8.00', '3.50', '4.00'],
            [5, 'LUXURY', '40.00', '0.00', '0.00'],
        ] as [$numero, $service, $cb, $pieces, $jetons]) {
            $em->getConnection()->insert('portique_importe', [
                'centre_id' => 45, 'date' => '2026-03-06', 'num_portique' => $numero,
                'service_vendu' => $service, 'paye_cb' => $cb, 'paye_pieces' => $pieces,
                'paye_jetons1' => $jetons, 'paye_total' => $cb + $pieces + $jetons, 'mode' => 'CB',
            ]);
        }

        $station = $this->centre(45);
        $portique = (new EquipementStation($station, 'P4', 'Portique 4', CategorieEquipement::PORTIQUE))
            ->setNumeroPortiqueImport(4);
        $borne = new EquipementStation($station, 'B1', 'Borne 1', CategorieEquipement::BORNE);
        $borne->associerPortique($portique);
        $id = new \ReflectionProperty(EquipementStation::class, 'id');
        $id->setValue($portique, 1);
        $id->setValue($borne, 2);
        $station->addEquipementStation($borne)->addEquipementStation($portique);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $initializer = new ReleveJournalierInitializer(
            $this->createStub(ReleveJournalierRepository::class),
            new PortiqueImporteRepository($registry),
        );
        $report = $initializer->loadOrCreate($station, new \DateTimeImmutable('2026-03-06'), new User());
        $mapper = new ReleveJournalierMapper();
        $dto = $mapper->toDTO($report);
        $dto->ventilationLavages = (new VentilationLavages(new PortiqueImporteRepository($registry)))->forReport($report);
        self::assertSame('12.50', $dto->ventilationLavages['p4-MINI']['cb']);
        self::assertSame('5.00', $dto->ventilationLavages['p4-LUMINA']['especes']);
        self::assertArrayNotHasKey('p4-RECHARGE', $dto->ventilationLavages);
        $form = Forms::createFormFactory()->create(CreateReleveJournalierType::class, $dto);
        $ventilation = $form->get('ventilationLavages');
        $ventilation->submit(['p4-MINI' => ['cb' => '11.50', 'especes' => '0', 'cheque' => '0', 'bl' => '0', 'jetons' => '1']], false);
        self::assertTrue($ventilation->isSynchronized());
        self::assertEquals(11.50, $ventilation->getData()['p4-MINI']['cb']);
        self::assertSame(1, $ventilation->getData()['p4-MINI']['jetons']);
        [$portiqueDTO, $borneDTO] = $dto->relevesEquipements;

        self::assertEquals(12.50, $portiqueDTO->cb);
        self::assertEquals(5.00, $portiqueDTO->especes);
        self::assertSame(1, $portiqueDTO->jetons);
        self::assertEquals(20.50, $borneDTO->totalCb);
        self::assertEquals(8.50, $borneDTO->totalEspeces);
        self::assertSame(3, $borneDTO->totalJetons);
        self::assertSame('0.00', $borneDTO->totalCheque);
        self::assertSame('0.00', $borneDTO->totalBl);

        $mapper->mapToEntity($dto, $report);
        $borneLine = $report->getRelevesEquipements()->first();
        self::assertSame('8.00', $borneLine->getCb());
        self::assertSame('3.50', $borneLine->getEspeces());
        self::assertSame(2, $borneLine->getJetons());
        $em->getConnection()->close();
    }

    public function testLatestImportsMatchTheExactPortiqueAndStation(): void
    {
        $em = $this->entityManager();
        $reseau = (new Reseau())->setNom('astikoto');
        (new \ReflectionProperty(Reseau::class, 'id'))->setValue($reseau, 1);
        foreach ([
            ['Portique 4.csv', 1, '2026-09-20'],
            ['Portique-4.csv', 1, '2026-09-21'],
            ['Portique 40.csv', 1, '2026-09-22'],
            ['Portique 4.csv', 2, '2026-09-23'],
        ] as [$filename, $centreId, $date]) {
            $em->getConnection()->insert('imported_files', [
                'filename' => $filename, 'centre_id' => $centreId,
                'reseau_id' => 1, 'file_hash' => 'test', 'imported_at' => $date . ' 10:00:00',
            ]);
        }
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $repository = new ImportedFilesRepository($registry);
        $latest = $repository->findLatestByPortiqueForCentre($reseau, $this->centre(1));
        self::assertCount(2, $latest);
        self::assertSame('Portique-4.csv', $latest[4]->getFilename());
        self::assertSame('Portique 40.csv', $latest[40]->getFilename());
        self::assertSame([], $repository->findLatestByPortiqueForCentre($reseau, $this->centre(3)));
        $em->getConnection()->close();
    }

    public function testImportAndDuplicatesAreScopedToTheStation(): void
    {
        $em = $this->entityManager();
        $service = new ImportAstikotoFileService($em, new CsvReader());
        $reseau = (new Reseau())->setNom('astikoto');
        (new \ReflectionProperty(Reseau::class, 'id'))->setValue($reseau, 1);
        $path = tempnam(sys_get_temp_dir(), 'astikoto');
        file_put_contents($path, "Export\nDate;Heure;Service vendu;Paye total;Mode\n24/09/2026;10:30;Lavage;12,50;CB\n");
        $file = new UploadedFile($path, 'Portique 4.csv', 'text/csv', null, true);

        try {
            self::assertSame(1, $service->importFromFileForCentre($file, $reseau, $this->centre(1)));
            self::assertSame(0, $service->importFromFileForCentre($file, $reseau, $this->centre(1)));
            self::assertTrue($service->wasLastFileSkipped());
            self::assertSame(1, $service->importFromFileForCentre($file, $reseau, $this->centre(2)));
            $rows = $em->getConnection()->fetchAllAssociative('SELECT centre_id, num_portique, date, paye_total FROM portique_importe ORDER BY centre_id');
            self::assertCount(2, $rows);
            self::assertSame([1, 2], array_column($rows, 'centre_id'));
            self::assertSame(4, $rows[0]['num_portique']);
            self::assertSame('2026-09-24', $rows[0]['date']);
            self::assertEquals(12.5, $rows[0]['paye_total']);
            self::assertEquals(2, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM imported_files'));
        } finally {
            unlink($path);
            $em->getConnection()->close();
        }
    }

    public function testFailedImportRollsBackAlreadyInsertedBatches(): void
    {
        $em = $this->entityManager();
        $service = new ImportAstikotoFileService($em, new CsvReader());
        $reseau = (new Reseau())->setNom('astikoto');
        (new \ReflectionProperty(Reseau::class, 'id'))->setValue($reseau, 1);
        $path = tempnam(sys_get_temp_dir(), 'astikoto');
        file_put_contents($path, "Export\nDate;Paye total;Mode\n" . str_repeat("24/09/2026;12,50;CB\n", 500) . "invalid;12,50;CB\n");
        try {
            try {
                $service->importFromFileForCentre(new UploadedFile($path, 'Portique 4.csv', 'text/csv', null, true), $reseau, $this->centre(1));
                self::fail('An invalid date must fail the import.');
            } catch (\RuntimeException $exception) {
                self::assertStringContainsString('Format de date invalide', $exception->getMessage());
            }
            self::assertEquals(0, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM portique_importe'));
            self::assertEquals(0, $em->getConnection()->fetchOne('SELECT COUNT(*) FROM imported_files'));
        } finally {
            unlink($path);
            $em->getConnection()->close();
        }
    }

    public function testStationRevenueUsesImportsUntilTheDailyReportIsSaved(): void
    {
        $em = $this->entityManager();
        (new SchemaTool($em))->createSchema(array_map($em->getClassMetadata(...), [
            ReleveJournalier::class, ReleveEquipement::class, ReleveProduit::class, RelevePrestation::class, EquipementStation::class,
        ]));
        $connection = $em->getConnection();
        foreach ([
            [45, '2026-03-06', 4, 'MINI', '90.00', null],
            [45, '2026-03-06', 4, 'RECHARGE', '20.00', '10.00'],
            [45, '2026-03-07', 5, 'LUXURY', '40.00', null],
            [46, '2026-03-06', 4, 'MINI', '99.00', null],
        ] as [$stationId, $date, $portique, $service, $cb, $coins]) {
            $connection->insert('portique_importe', [
                'centre_id' => $stationId, 'date' => $date, 'num_portique' => $portique,
                'service_vendu' => $service, 'paye_cb' => $cb, 'paye_pieces' => $coins,
                'paye_total' => $cb + ($coins ?? 0), 'mode' => 'CB',
            ]);
        }

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($em);
        $calculator = new ReleveRevenueCalculator(
            new ReleveEquipementRepository($registry),
            new ReleveProduitRepository($registry),
            new RelevePrestationRepository($registry),
            new PortiqueImporteRepository($registry),
        );
        $station = $this->centre(45);
        $day = new \DateTimeImmutable('2026-03-06');
        $consultation = new ConsultationLavage(
            new PortiqueImporteRepository($registry),
            new ReleveJournalierRepository($registry),
            new ReleveJournalierMapper(),
            new ReleveTotalsCalculator(),
            $calculator,
            new RelevePeriodSummary(),
        );
        $nextDay = $day->modify('+1 day');
        $filtered = $consultation->forPeriod($station, $day, $nextDay, ['MINI']);
        self::assertSame(9000, $filtered['period']);
        self::assertSame(9000, $filtered['station']['portiques']['Portique 4']['cb']);
        self::assertNull($filtered['station']['bornes']['Borne associée au portique 4']);
        $unfiltered = $consultation->forPeriod($station, $day, $nextDay, []);
        self::assertSame(3000, $unfiltered['station']['bornes']['Borne associée au portique 4']['total']);
        self::assertSame(12000, $unfiltered['station']['totauxBornes']['Borne associée au portique 4']['total']);
        self::assertSame(9000, $filtered['month']);
        self::assertSame(9000, $filtered['year']);
        self::assertSame(0, $filtered['day']);
        self::assertSame(4000, $consultation->forPeriod($station, $day, $nextDay, ['MINI', 'LUXURY'])['day']);
        self::assertSame(12000, $calculator->getImportedDailyRevenue($station, $day));
        self::assertSame(16000, $calculator->getMonthlyRevenue($station, $day)->getTotalCents());
        self::assertSame(16000, $calculator->getAnnualRevenueBreakdown($station, $day)->getTotalCents());
        self::assertSame(16000, $calculator->getAnnualRevenues($station, $day)[2]['revenueCents']);

        $connection->insert('releve_journalier', [
            'id' => 1, 'centre_id' => 45, 'date_releve' => '2026-03-06', 'statut' => 'brouillon',
            'created_by_id' => 1, 'updated_by_id' => 1,
            'created_at' => '2026-03-07 10:00:00', 'updated_at' => '2026-03-07 10:00:00',
        ]);
        $connection->insert('equipement_station', [
            'id' => 1, 'centre_id' => 45, 'code' => 'P4', 'libelle' => 'Portique 4',
            'categorie' => CategorieEquipement::PORTIQUE->value, 'numero_portique_import' => 4,
        ]);
        $connection->insert('releve_equipement', ['releve_journalier_id' => 1, 'equipement_id' => 1, 'cb' => '115.00']);
        $connection->insert('releve_produit', ['releve_journalier_id' => 1, 'designation' => 'Produit', 'cb' => '5.00']);
        $connection->insert('releve_prestation', ['releve_journalier_id' => 1, 'nom' => 'Prestation', 'en_compte' => '5.00']);

        self::assertNull($calculator->getImportedDailyRevenue($station, $day));
        self::assertSame(9900, $calculator->getImportedDailyRevenue($this->centre(46), $day));
        self::assertSame(16500, $calculator->getMonthlyRevenue($station, $day)->getTotalCents());
        self::assertSame(16500, $calculator->getAnnualRevenueBreakdown($station, $day)->getTotalCents());
        self::assertSame(16500, $calculator->getAnnualRevenues($station, $day)[2]['revenueCents']);
        $historical = $consultation->forPeriod($station, $day, $day, ['MINI']);
        self::assertSame(9000, $historical['period']);
        self::assertSame(-500, $historical['adjustment']);
        $connection->update('releve_journalier', [
            'ventilation_lavages' => json_encode(['p4-MINI' => ['cb' => '105.00', 'especes' => '0.00', 'jetons' => 0]], JSON_THROW_ON_ERROR),
        ], ['id' => 1]);
        $em->clear();
        $filtered = $consultation->forPeriod($station, $day, $nextDay, ['MINI']);
        self::assertSame(10500, $filtered['period']);
        self::assertSame(1000, $filtered['adjustment']);
        self::assertSame(16500, $consultation->forPeriod($station, $day, $nextDay, [])['period']);
        self::assertSame(500, $consultation->forPeriod($station, $day, $nextDay, [])['sections']['produits']['totals']['total']);
        $connection->close();
    }

    private function entityManager(): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(glob(dirname(__DIR__, 3) . '/src/*/Entity', GLOB_ONLYDIR), true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER));
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), $config);
        (new SchemaTool($em))->createSchema([$em->getClassMetadata(PortiqueImporte::class), $em->getClassMetadata(ImportedFiles::class)]);

        return $em;
    }

    private function centre(int $id): Centre
    {
        $centre = (new Centre())->setType(TypeCentre::STATION_LAVAGE);
        (new \ReflectionProperty(Centre::class, 'id'))->setValue($centre, $id);

        return $centre;
    }
}
