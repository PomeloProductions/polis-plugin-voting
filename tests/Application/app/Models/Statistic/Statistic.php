<?php

declare(strict_types=1);

namespace App\Models\Statistic;

use Polis\Models\Statistic\Statistic as PolisStatistic;

/**
 * Dummy-consumer concrete for the polis-laravel statistic engine. The engine
 * type-hints `App\Models\Statistic\Statistic`, resolving to the consumer's
 * subclass; this is the voting plugin's harness equivalent so the Phase-4
 * statistic specs can be seeded + recomputed against a real DB.
 */
class Statistic extends PolisStatistic {}
