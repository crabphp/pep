<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Binary;
use Ceb\Ast\Call;
use Ceb\Ast\Expression;
use Ceb\Ast\Integer;
use Ceb\Ast\Name;
use Ceb\Ast\Negate;

/** Refuses programs that mean nothing. The only type so far is int, and only `print` gives no value. */
final class Checker
{
    /** @var list<Problem> */
    public array $problems = [];

    /** @param list<Expression> $statements */
    public function check(array $statements): void
    {
        foreach ($statements as $statement) {
            try {
                if ($statement instanceof Call) {
                    $this->call($statement);
                    continue;
                }
                $this->value($statement);
                $this->problems[] = new Problem($statement->position, 'This value is not used.', 'print(...)');
            } catch (Problem $problem) {
                $this->problems[] = $problem;
            }
        }
    }

    private function call(Call $call): void
    {
        if ($call->function !== 'print') {
            throw new Problem($call->position, "There is no function `{$call->function}`. This version of Ceb has only `print`.");
        }
        if (count($call->arguments) !== 1) {
            throw new Problem($call->position, '`print` takes one value, and got ' . count($call->arguments) . '.');
        }
        $this->value($call->arguments[0]);
    }

    private function value(Expression $expression): void
    {
        if ($expression instanceof Binary) {
            $this->value($expression->left);
            $this->value($expression->right);
        } elseif ($expression instanceof Negate) {
            $this->value($expression->operand);
        } elseif ($expression instanceof Name) {
            throw new Problem($expression->position, "There is nothing called `{$expression->name}`.");
        } elseif ($expression instanceof Call) {
            $this->call($expression);
            throw new Problem($expression->position, "`{$expression->function}` gives no value back.");
        } elseif (!$expression instanceof Integer) {
            throw new \LogicException('Unchecked expression ' . $expression::class);
        }
    }
}
