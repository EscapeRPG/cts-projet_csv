<?php

namespace App\ReleveLavage\Service;

use App\Organisation\Enum\CategorieEquipement;
use App\ReleveLavage\Entity\ReleveJournalier;
use App\ReleveLavage\Repository\PortiqueImporteRepository;

final readonly class VentilationLavages
{
    public function __construct(private PortiqueImporteRepository $imports)
    {
    }

    public function forReport(ReleveJournalier $report): array
    {
        $date = $report->getDateReleve();
        $ventilation = $report->getVentilationLavages();
        if ($ventilation === null) {
            $ventilation = self::fromImports($this->imports->aggregateByService($report->getCentre(), $date, $date->modify('+1 day')));
        }

        foreach ($report->getRelevesEquipements() as $line) {
            $equipment = $line->getEquipement();
            if ($equipment?->getCategorie() !== CategorieEquipement::PORTIQUE) {
                continue;
            }

            $number = $equipment->getNumeroPortiqueImport();
            $key = $number !== null ? 'p'.$number : 'e'.$equipment->getId();
            foreach (PortiqueImporteRepository::LAVAGES as $service) {
                $ventilation[$key.'-'.$service] ??= ['cb' => '0.00', 'especes' => '0.00', 'cheque' => '0.00', 'bl' => '0.00', 'jetons' => 0];
            }
        }

        ksort($ventilation, SORT_NATURAL);

        return $ventilation;
    }

    public static function fromImports(array $rows): array
    {
        $ventilation = [];
        foreach ($rows as $row) {
            if (in_array($row['service'], PortiqueImporteRepository::LAVAGES, true)) {
                $ventilation['p'.$row['numero'].'-'.$row['service']] = [
                    'cb' => $row['cb'], 'especes' => $row['especes'], 'cheque' => '0.00', 'bl' => '0.00', 'jetons' => $row['jetons'],
                ];
            }
        }

        return $ventilation;
    }
}
