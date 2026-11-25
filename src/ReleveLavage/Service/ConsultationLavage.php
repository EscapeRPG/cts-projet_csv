<?php

namespace App\ReleveLavage\Service;

use App\Organisation\Entity\Centre;
use App\Organisation\Enum\CategorieEquipement;
use App\ReleveLavage\Repository\PortiqueImporteRepository;
use App\ReleveLavage\Repository\ReleveJournalierRepository;
use App\Shared\Money\MoneyToCents;

final readonly class ConsultationLavage
{
    public function __construct(
        private PortiqueImporteRepository $imports,
        private ReleveJournalierRepository $reports,
        private ReleveJournalierMapper $mapper,
        private ReleveTotalsCalculator $calculator,
        private ReleveRevenueCalculator $revenue,
        private RelevePeriodSummary $periodSummary,
    ) {
    }

    public function forPeriod(Centre $station, \DateTimeImmutable $from, \DateTimeImmutable $to, array $services): array
    {
        $yearStart = $to->setDate((int) $to->format('Y'), 1, 1);
        $yearEnd = $yearStart->modify('+1 year');
        $monthStart = $to->modify('first day of this month');
        $monthEnd = $monthStart->modify('+1 month');
        $firstDay = $from->format('Y-m-d');
        $lastDay = $to->format('Y-m-d');
        $firstOfMonth = $monthStart->format('Y-m-d');
        $nextMonth = $monthEnd->format('Y-m-d');
        $firstOfYear = $yearStart->format('Y-m-d');
        $referenceYear = (int) $to->format('Y');
        $referenceMonth = $to->format('m');
        $queryStart = min($from, $yearStart->modify('-2 years'));
        $importsByDay = $reportsByDay = [];
        foreach ($this->imports->aggregateByService($station, $queryStart, $yearEnd) as $row) {
            $importsByDay[$row['date']->format('Y-m-d')][] = $row;
        }
        foreach ($this->reports->findForPeriod($station, $queryStart, $yearEnd) as $report) {
            $reportsByDay[$report->getDateReleve()->format('Y-m-d')] = $report;
        }

        $equipmentLabels = $borneLabels = [];
        foreach ($station->getEquipementsStation() as $equipment) {
            $number = $equipment->getNumeroPortiqueImport();
            $equipmentLabels[$number !== null ? 'p'.$number : 'e'.$equipment->getId()] = $equipment->getLibelle();
            $associatedNumber = $equipment->getPortiqueAssocie()?->getNumeroPortiqueImport();
            if ($associatedNumber !== null) {
                $borneLabels[$associatedNumber] = $equipment->getLibelle();
            }
        }

        $selected = $services !== [];
        $result = [
            'day' => 0, 'month' => 0, 'year' => 0, 'period' => 0,
            'days' => [], 'lavages' => [], 'adjustment' => 0,
            'unavailableDays' => 0, 'bornes' => array_values($borneLabels),
            'station' => ['portiques' => [], 'bornes' => [], 'totauxBornes' => [], 'autres' => []],
            'monthBreakdown' => ['equipements' => 0, 'produits' => 0, 'prestations' => 0],
            'yearBreakdown' => ['equipements' => 0, 'produits' => 0, 'prestations' => 0],
        ];
        $annual = $monthly = array_fill_keys(range($referenceYear - 2, $referenceYear), 0);
        $stationRows = &$result['station'];
        $dates = array_unique([...array_keys($importsByDay), ...array_keys($reportsByDay)]);
        sort($dates);
        foreach ($dates as $date) {
            $imported = $importsByDay[$date] ?? [];
            $report = $reportsByDay[$date] ?? null;
            $inPeriod = $date >= $firstDay && $date <= $lastDay;
            $ventilation = $report?->getVentilationLavages() ?? VentilationLavages::fromImports($imported);
            $importedTotal = 0;
            foreach ($imported as $row) {
                $amount = self::washRevenue($row);
                $importedTotal += $amount;
                $isWash = in_array($row['service'], PortiqueImporteRepository::LAVAGES, true);
                $borneLabel = $borneLabels[$row['numero']] ?? 'Borne associée au portique '.$row['numero'];
                if ($isWash) {
                    $label = $equipmentLabels['p'.$row['numero']] ?? 'Portique '.$row['numero'];
                } else {
                    $label = $borneLabel;
                    if ($inPeriod) {
                        $result['bornes'][] = $label;
                    }
                }
                if ($inPeriod && !$selected && $report === null) {
                    $group = $isWash ? 'portiques' : 'bornes';
                    self::addAmounts($stationRows[$group][$label], $row);
                    self::addAmounts($stationRows['totauxBornes'][$borneLabel], $row);
                    $stationRows['bornes'][$borneLabel] ??= self::emptyAmounts();
                }
            }
            $global = $importedTotal;
            $breakdown = ['equipements' => $global, 'produits' => 0, 'prestations' => 0];
            $adjustment = 0;
            if ($report !== null) {
                $totals = $this->calculator->calculate($this->mapper->toDTO($report));
                $global = $totals->caJourCents;
                $breakdown = [
                    'equipements' => $totals->equipements['total'], 'produits' => $totals->produits['total'],
                    'prestations' => $totals->prestations['total'],
                ];
                foreach ($report->getRelevesEquipements() as $line) {
                    $equipmentEntity = $line->getEquipement();
                    $label = $equipmentEntity->getLibelle();
                    $amounts = [
                        'cb' => $line->getCb(), 'especes' => $line->getEspeces(), 'cheque' => $line->getCheque(),
                        'jetons' => $line->getJetons(), 'bl' => $line->getBl(),
                    ];
                    $amount = self::washRevenue($amounts);
                    $category = $equipmentEntity->getCategorie();
                    if ($inPeriod && $selected && $category === CategorieEquipement::BORNE) {
                        $result['bornes'][] = $label;
                    }
                    if ($category === CategorieEquipement::PORTIQUE) {
                        $adjustment += $amount;
                    }
                    if ($inPeriod && !$selected) {
                        $group = match ($category) {
                            CategorieEquipement::PORTIQUE => 'portiques',
                            CategorieEquipement::BORNE => 'bornes',
                            default => 'autres',
                        };
                        self::addAmounts($stationRows[$group][$label], $amounts);
                        if ($category === CategorieEquipement::BORNE) {
                            self::addAmounts($stationRows['totauxBornes'][$label], [
                                'cb' => $line->getTotalCb(), 'especes' => $line->getTotalEspeces(),
                                'cheque' => $line->getTotalCheque(), 'jetons' => $line->getTotalJetons(), 'bl' => $line->getTotalBl(),
                            ]);
                        }
                    }
                }
                $adjustment -= array_sum(array_map(self::washRevenue(...), $ventilation));
                if ($report->getVentilationLavages() === null && $imported !== []) {
                    $adjustment = $totals->equipements['total'] - $importedTotal;
                }
            }

            $washRevenue = 0;
            foreach ($ventilation as $key => $amounts) {
                [$portique, $service] = explode('-', $key, 2);
                if ($selected && !in_array($service, $services, true)) {
                    continue;
                }
                $washRevenue += self::washRevenue($amounts);
                if ($inPeriod) {
                    $label = $equipmentLabels[$portique]
                        ?? (str_starts_with($portique, 'p') ? 'Portique ' : 'Équipement ').substr($portique, 1);
                    self::addAmounts($result['lavages'][$label][$service], $amounts);
                    if ($selected) {
                        self::addAmounts($stationRows['portiques'][$label], $amounts);
                    }
                }
            }

            $amount = $selected ? $washRevenue : $global;
            $year = (int) substr($date, 0, 4);
            if (isset($annual[$year])) {
                $annual[$year] += $amount;
                if (substr($date, 5, 2) === $referenceMonth) {
                    $monthly[$year] += $amount;
                }
            }
            if ($selected) {
                $breakdown = ['equipements' => $washRevenue, 'produits' => 0, 'prestations' => 0];
            }
            if ($inPeriod) {
                $result['period'] += $amount;
                $result['days'][$date] = $amount;
                $result['adjustment'] += $adjustment;
                $result['unavailableDays'] += (int) ($report !== null && $report->getVentilationLavages() === null && $imported === []);
            }
            if ($date === $lastDay) {
                $result['day'] = $amount;
            }
            if ($date >= $firstOfMonth && $date < $nextMonth) {
                $result['month'] += $amount;
                foreach ($breakdown as $section => $cents) {
                    $result['monthBreakdown'][$section] += $cents;
                }
            }
            if ($date >= $firstOfYear) {
                $result['year'] += $amount;
                foreach ($breakdown as $section => $cents) {
                    $result['yearBreakdown'][$section] += $cents;
                }
            }
        }

        if ($selected) {
            $result['station']['bornes'] = array_fill_keys($result['bornes'], null);
            $result['station']['totauxBornes'] = $result['station']['bornes'];
        }
        foreach ($station->getEquipementsStation() as $equipment) {
            if (!$equipment->isActive()) {
                continue;
            }
            $label = $equipment->getLibelle();
            switch ($equipment->getCategorie()) {
                case CategorieEquipement::PORTIQUE:
                    $stationRows['portiques'][$label] ??= self::emptyAmounts();
                    break;
                case CategorieEquipement::BORNE:
                    if (!array_key_exists($label, $stationRows['bornes'])) {
                        $stationRows['bornes'][$label] = $selected ? null : self::emptyAmounts();
                    }
                    if (!array_key_exists($label, $stationRows['totauxBornes'])) {
                        $stationRows['totauxBornes'][$label] = null;
                    }
                    break;
                default:
                    if (!$selected) {
                        $stationRows['autres'][$label] ??= self::emptyAmounts();
                    }
            }
        }
        foreach ($stationRows as &$group) {
            uksort($group, 'strnatcasecmp');
        }
        unset($group, $stationRows);
        $periodSummary = $this->periodSummary->build(array_filter(
            $reportsByDay,
            static fn (string $date): bool => $date >= $firstDay && $date <= $lastDay,
            ARRAY_FILTER_USE_KEY,
        ));
        $result['comments'] = $periodSummary['comments'];
        $result['sections'] = $selected ? $this->periodSummary->build([])['sections'] : $periodSummary['sections'];
        $result['annualRevenues'] = $this->revenue->buildAnnualRevenues(array_map(
            static fn (int $year, int $amount): array => ['annee' => $year, 'mois' => 1, 'revenueCents' => $amount, 'ca' => $amount / 100],
            array_keys($annual),
            $annual,
        ), $to);
        $result['monthlyComparisons'] = [];
        foreach ([$referenceYear - 1, $referenceYear - 2] as $year) {
            $result['monthlyComparisons'][] = [
                'year' => $year,
                'revenueCents' => $monthly[$year],
                'evolution' => $this->revenue->compareRevenues($monthly[$referenceYear], $monthly[$year]),
            ];
        }

        return $result;
    }

    private static function emptyAmounts(): array
    {
        return ['cb' => 0, 'especes' => 0, 'cheque' => 0, 'jetons' => 0, 'bl' => 0, 'total' => 0];
    }

    private static function addAmounts(?array &$target, array $amounts): void
    {
        if (array_filter($amounts, static fn (mixed $value): bool => $value !== null) === []) {
            return;
        }
        $target ??= self::emptyAmounts();
        foreach (['cb', 'especes', 'cheque', 'bl'] as $field) {
            $target[$field] += MoneyToCents::moneyToCents($amounts[$field] ?? '0');
        }
        $target['jetons'] += $amounts['jetons'] ?? 0;
        $target['total'] += self::washRevenue([
            'cb' => $amounts['cb'] ?? '0', 'especes' => $amounts['especes'] ?? '0',
            'cheque' => $amounts['cheque'] ?? '0', 'bl' => $amounts['bl'] ?? '0',
        ]);
    }

    private static function washRevenue(array $amounts): int
    {
        return MoneyToCents::moneyToCents($amounts['cb']) + MoneyToCents::moneyToCents($amounts['especes'])
            + MoneyToCents::moneyToCents($amounts['cheque'] ?? '0') + MoneyToCents::moneyToCents($amounts['bl'] ?? '0');
    }
}
