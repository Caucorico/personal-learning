<?php
declare(strict_types=1);

namespace Atelier\Application;

use RuntimeException;

final class OutputLimitExceeded extends RuntimeException
{
    public function __construct(string $model, int $limit)
    {
        parent::__construct(sprintf(
            'Le modèle %s a atteint sa limite de sortie (%s tokens). '
            .'Tu peux modifier « Limite de sortie » dans Réglages → Connexions et modèles ou envoyer une demande plus courte.',
            $model,
            number_format($limit, 0, ',', ' '),
        ));
    }
}
