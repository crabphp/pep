<?php

declare(strict_types=1);

namespace Ceb\Ir;

/** One simple step. Values are numbered. A variable keeps its number; others are reused once their statement is over. */
abstract readonly class Step {}
