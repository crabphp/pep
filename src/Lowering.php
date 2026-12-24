<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Binary;
use Ceb\Ast\Call;
use Ceb\Ast\Expression;
use Ceb\Ast\Integer;
use Ceb\Ast\Negate;
use Ceb\Ir\Calculate;
use Ceb\Ir\Constant;
use Ceb\Ir\PrintInteger;
use Ceb\Ir\Program;
use Ceb\Ir\Step;

/** A checked tree to IR. */
final class Lowering
{
    /** @var list<Step> */
    private array $steps = [];
    private int $values = 0;
    private int $most = 0;

    /** @param list<Expression> $statements */
    public function lower(array $statements): Program
    {
        foreach ($statements as $statement) {
            if (!$statement instanceof Call) {
                throw new \LogicException('The checker let a statement without effect through.');
            }
            $this->steps[] = new PrintInteger($this->value($statement->arguments[0]));
            // Nothing outlives its statement yet, so the next one reuses the numbers.
            $this->most = max($this->most, $this->values);
            $this->values = 0;
        }

        return new Program($this->steps, $this->most);
    }

    private function value(Expression $expression): int
    {
        if ($expression instanceof Integer) {
            $result = $this->values++;
            $this->steps[] = new Constant($result, $expression->value);
            return $result;
        }
        if ($expression instanceof Negate) {
            $zero = $this->values++;
            $this->steps[] = new Constant($zero, 0);
            return $this->calculate(Operator::Subtract, $zero, $this->value($expression->operand), $expression->position);
        }
        if ($expression instanceof Binary) {
            $left = $this->value($expression->left);
            return $this->calculate($expression->operator, $left, $this->value($expression->right), $expression->position);
        }

        throw new \LogicException('No IR for ' . $expression::class);
    }

    private function calculate(Operator $operator, int $left, int $right, Position $position): int
    {
        $result = $this->values++;
        $this->steps[] = new Calculate($result, $operator, $left, $right, $position);

        return $result;
    }
}
