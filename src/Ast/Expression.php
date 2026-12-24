<?php

declare(strict_types=1);

namespace Ceb\Ast;

/** Something that can have a value. It can stand alone as a statement too. */
abstract readonly class Expression extends Node {}
