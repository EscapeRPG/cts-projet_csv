<?php

namespace App\ReleveLavage\Service;

use App\ReleveLavage\Entity\ReleveEquipement;
use App\ReleveLavage\Entity\ReleveJournalier;
use App\ReleveLavage\Form\Model\ReleveEquipementDTO;
use App\ReleveLavage\Form\Model\ReleveJournalierDTO;
use App\Shared\Money\MoneyToCents;

final readonly class ReleveJournalierMapper
{
    public function toDTO(ReleveJournalier $releve): ReleveJournalierDTO
    {
        $dto = new ReleveJournalierDTO();
        $dto->commentaire = $releve->getCommentaire();
        $equipmentLines = $releve->getRelevesEquipements()->toArray();
        usort($equipmentLines, self::compareEquipmentLines(...));
        $lines = [];

        foreach ($equipmentLines as $line) {
            if (($equipment = $line->getEquipement()) !== null) {
                $lines[spl_object_id($equipment)] = $line;
            }
        }

        foreach ($equipmentLines as $line) {
            $portique = $line->getEquipement()?->getPortiqueAssocie();
            $portiqueLine = $portique !== null ? ($lines[spl_object_id($portique)] ?? null) : null;
            $dto->relevesEquipements[] = $this->equipmentToDTO($line, $portiqueLine);
        }

        $dto->relevesProduits = $releve->getRelevesProduits()->toArray();
        $dto->relevesPrestations = $releve->getRelevesPrestations()->toArray();

        return $dto;
    }

    public function mapToEntity(ReleveJournalierDTO $dto, ReleveJournalier $releve): void
    {
        $releve->setCommentaire($dto->commentaire);
        $dtoByEquipmentId = [];
        foreach ($dto->relevesEquipements as $lineDTO) {
            if ($lineDTO->equipementId !== null) {
                $dtoByEquipmentId[$lineDTO->equipementId] = $lineDTO;
            }
        }

        foreach ($releve->getRelevesEquipements() as $line) {
            $id = $line->getEquipement()?->getId();
            $lineDTO = $id !== null ? ($dtoByEquipmentId[$id] ?? null) : null;
            if (!$lineDTO instanceof ReleveEquipementDTO) {
                throw new \DomainException('Une ligne d’équipement est absente du formulaire.');
            }

            $portiqueId = $line->getEquipement()?->getPortiqueAssocie()?->getId();
            $portiqueDTO = $portiqueId !== null ? ($dtoByEquipmentId[$portiqueId] ?? null) : null;
            $this->applyEquipmentDTO($lineDTO, $line, $portiqueDTO);
        }

        foreach ($releve->getRelevesProduits()->toArray() as $product) {
            if (!in_array($product, $dto->relevesProduits, true)) {
                $releve->removeReleveProduit($product);
            }
        }

        foreach ($dto->relevesProduits as $product) {
            $releve->addReleveProduit($product);
        }

        foreach ($releve->getRelevesPrestations()->toArray() as $prestation) {
            if (!in_array($prestation, $dto->relevesPrestations, true)) {
                $releve->removeRelevePrestation($prestation);
            }
        }

        foreach ($dto->relevesPrestations as $prestation) {
            $releve->addRelevePrestation($prestation);
        }
    }

    private function equipmentToDTO(ReleveEquipement $line, ?ReleveEquipement $portique): ReleveEquipementDTO
    {
        $dto = new ReleveEquipementDTO();
        $dto->equipementId = $line->getEquipement()?->getId();
        $dto->categorie = $line->getEquipement()?->getCategorie();
        $dto->cb = $line->getCb();
        $dto->especes = $line->getEspeces();
        $dto->cheque = $line->getCheque();
        $dto->jetons = $line->getJetons();
        $dto->bl = $line->getBl();
        $dto->totalCb = $line->getTotalCb();
        $dto->totalEspeces = $line->getTotalEspeces();
        $dto->totalCheque = $line->getTotalCheque();
        $dto->totalJetons = $line->getTotalJetons();
        $dto->totalBl = $line->getTotalBl();

        return $dto;
    }

    private function applyEquipmentDTO(
        ReleveEquipementDTO  $dto,
        ReleveEquipement     $line,
        ?ReleveEquipementDTO $portique
    ): void
    {
        if (!$dto->isBorne()) {
            $line
                ->setCb($dto->cb)
                ->setEspeces($dto->especes)
                ->setCheque($dto->cheque)
                ->setJetons($dto->jetons)
                ->setBl($dto->bl);

            return;
        }

        $line
            ->setTotalCb($dto->totalCb)
            ->setTotalEspeces($dto->totalEspeces)
            ->setTotalCheque($dto->totalCheque)
            ->setTotalJetons($dto->totalJetons)
            ->setTotalBl($dto->totalBl)
            ->setCb($dto->totalCb === null ? '0.00' : $this->subtractMoney($dto->totalCb, $portique?->cb ?? '0'))
            ->setEspeces($dto->totalEspeces === null ? '0.00' : $this->subtractMoney($dto->totalEspeces, $portique?->especes ?? '0'))
            ->setCheque($dto->totalCheque === null ? '0.00' : $this->subtractMoney($dto->totalCheque, $portique?->cheque ?? '0'))
            ->setJetons($dto->totalJetons === null ? 0 : $dto->totalJetons - ($portique?->jetons ?? 0))
            ->setBl($dto->totalBl === null ? '0.00' : $this->subtractMoney($dto->totalBl, $portique?->bl ?? '0'));
    }

    private function addMoney(string $left, string $right): string
    {
        return $this->centsToMoney(MoneyToCents::moneyToCents($left) + MoneyToCents::moneyToCents($right));
    }

    private function subtractMoney(string $left, string $right): string
    {
        return $this->centsToMoney(MoneyToCents::moneyToCents($left) - MoneyToCents::moneyToCents($right));
    }

    private function centsToMoney(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $absolute = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($absolute, 100), $absolute % 100);
    }

    private static function compareEquipmentLines(ReleveEquipement $left, ReleveEquipement $right): int
    {
        return ($left->getEquipement()?->getId() ?? PHP_INT_MAX)
            <=> ($right->getEquipement()?->getId() ?? PHP_INT_MAX);
    }
}
