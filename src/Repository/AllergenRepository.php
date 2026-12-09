<?php

namespace App\Repository;

use App\Entity\Allergen;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class AllergenRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Allergen::class);
    }

    /** @return Allergen[] */
    public function findAllOrdered(): array
    {
        // With every allergen's names (all of them — a collection filtered
        // by locale would lose the default-language/English fallback):
        // callers show the name of each one, which would otherwise be a
        // query per allergen.
        return $this->createQueryBuilder('a')
            ->addSelect('t')
            ->leftJoin('a.translations', 't')
            ->orderBy('a.position', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /** @return array<string, Allergen> code => Allergen */
    public function findAllIndexedByCode(): array
    {
        $indexed = [];
        foreach ($this->findAllOrdered() as $allergen) {
            $indexed[$allergen->getCode()] = $allergen;
        }

        return $indexed;
    }
}
