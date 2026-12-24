<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Assignment;
use Ceb\Ast\Binary;
use Ceb\Ast\Boolean;
use Ceb\Ast\Compare;
use Ceb\Ast\Declaration;
use Ceb\Ast\Expression;
use Ceb\Ast\ForRange;
use Ceb\Ast\FunctionDeclaration;
use Ceb\Ast\IfElse;
use Ceb\Ast\Integer;
use Ceb\Ast\Leave;
use Ceb\Ast\Logic;
use Ceb\Ast\Name;
use Ceb\Ast\Negate;
use Ceb\Ast\Node;
use Ceb\Ast\Not;
use Ceb\Ast\ReturnResult;
use Ceb\Ast\WhileLoop;
use Ceb\Ir\Block;
use Ceb\Ir\Branch;
use Ceb\Ir\BranchCompare;
use Ceb\Ir\Calculate;
use Ceb\Ir\Constant;
use Ceb\Ir\Copy;
use Ceb\Ir\Ending;
use Ceb\Ir\Jump;
use Ceb\Ir\PrintValue;
use Ceb\Ir\ReturnValue;
use Ceb\Ir\Routine;
use Ceb\Ir\Step;

/** A checked tree to IR. */
final class Lowering
{
    /** The script's own name, which no function can have. */
    public const string SCRIPT = '';

    private Routine $routine;
    private Block $block;

    /** How many blocks there are, over all routines. */
    private int $blocks = 0;

    /** The next free value. */
    private int $next = 0;

    /** @var array<string, int> The checker made sure that names do not hide each other. */
    private array $variables = [];

    /** @var list<array{Block, Block}> For each loop, where `continue` and `break` go. */
    private array $loops = [];

    public function __construct(
        private readonly Checked $program,
    ) {}

    /** @return list<Routine> The script first. */
    public function lower(): array
    {
        $script = $this->program->script;
        $routines = [$this->routine(self::SCRIPT, $script, [])];
        foreach ($script->statements as $statement) {
            if ($statement instanceof FunctionDeclaration) {
                $names = array_map(static fn(Ast\Parameter $parameter): string => $parameter->name, $statement->parameters);
                $routines[] = $this->routine($statement->name, $statement->body, $names, $statement->position);
            }
        }

        return $routines;
    }

    /** @param list<string> $parameters */
    private function routine(string $name, Ast\Block $body, array $parameters, ?Position $position = null): Routine
    {
        $this->routine = new Routine($name, $position ?? $body->position);
        $this->variables = array_flip($parameters);
        $this->next = $this->routine->values = count($parameters);
        $this->loops = [];
        $this->start($this->newBlock());

        $signature = $this->program->functions[$name] ?? null;
        $result = $signature !== null && $signature->result->hasValue() ? $this->allocate() : null;
        $this->block($body, $result);
        $this->end(new ReturnValue($result));

        return $this->routine;
    }

    /** @param ?int $result Where the value of the block goes, if it is wanted. */
    private function block(Ast\Block $block, ?int $result): void
    {
        $last = count($block->statements) - 1;
        $free = $this->next;
        foreach ($block->statements as $index => $statement) {
            $this->statement($statement, $index === $last ? $result : null);
        }
        $this->next = $free;
    }

    private function statement(Node $node, ?int $result): void
    {
        $free = $this->next;
        if ($node instanceof Declaration) {
            // The variable takes the first free value, and what its own line needed after that is free again.
            $variable = $this->allocate();
            $this->into($variable, $node->value);
            $this->variables[$node->name] = $variable;
            $this->next = $variable + 1;
            return;
        }

        if ($node instanceof IfElse) {
            $this->if($node, $result);
        } elseif ($node instanceof Expression) {
            if ($result !== null) {
                $this->into($result, $node);
            } else {
                $this->call($node instanceof Ast\Call ? $node : throw new \LogicException('An unused value got through.'), null);
            }
        } elseif ($node instanceof Assignment) {
            $this->assignment($node);
        } elseif ($node instanceof WhileLoop) {
            $this->while($node);
        } elseif ($node instanceof ForRange) {
            $this->for($node);
        } elseif ($node instanceof Leave) {
            [$continue, $break] = $this->loops[count($this->loops) - 1];
            $this->end(new Jump($node->loop ? $break : $continue));
        } elseif ($node instanceof ReturnResult) {
            $this->end(new ReturnValue($node->value === null ? null : $this->value($node->value)));
        } elseif (!$node instanceof FunctionDeclaration) {
            throw new \LogicException('No IR for ' . $node::class);
        }
        $this->next = $free;
    }

    private function assignment(Assignment $node): void
    {
        $variable = $this->variables[$node->name];
        if ($node->operator === null) {
            $this->into($variable, $node->value);
            return;
        }
        $before = $this->read($variable, [$node->value]);
        $this->add(new Calculate($variable, $node->operator, $before, $this->value($node->value), $node->position));
    }

    private function while(WhileLoop $node): void
    {
        $test = $this->newBlock();
        $body = $this->newBlock();
        $after = $this->newBlock();
        $this->end(new Jump($test));
        $this->start($test);
        $this->condition($node->condition, $body, $after);
        $this->loop($body, $node->body, $test, $after);
        $this->end(new Jump($test));
        $this->start($after);
    }

    private function for(ForRange $node): void
    {
        $counter = $this->allocate();
        $this->into($counter, $node->from);
        $to = $this->allocate();
        $this->into($to, $node->to);
        $this->variables[$node->name] = $counter;

        $test = $this->newBlock();
        $body = $this->newBlock();
        $step = $this->newBlock();
        $after = $this->newBlock();
        $this->end(new Jump($test));
        $this->start($test);
        $this->end(new BranchCompare(Comparison::Less, $counter, $to, $body, $after));
        $this->loop($body, $node->body, $step, $after);
        $this->end(new Jump($step));
        $this->start($step);
        // Cannot overflow: the counter is below the end of the range.
        $this->add(new Calculate($counter, Operator::Add, $counter, $this->constant(1), $node->position));
        $this->end(new Jump($test));
        $this->start($after);
    }

    private function loop(Block $start, Ast\Block $body, Block $continue, Block $break): void
    {
        $this->start($start);
        $this->loops[] = [$continue, $break];
        $this->block($body, null);
        array_pop($this->loops);
    }

    private function if(IfElse $node, ?int $result): void
    {
        $then = $this->newBlock();
        $else = $node->else === null ? null : $this->newBlock();
        $after = $this->newBlock();
        $this->condition($node->condition, $then, $else ?? $after);
        $this->start($then);
        $this->block($node->then, $result);
        $this->end(new Jump($after));
        if ($else !== null) {
            $this->start($else);
            $this->block($node->else ?? throw new \LogicException(), $result);
            $this->end(new Jump($after));
        }
        $this->start($after);
    }

    private function condition(Expression $node, Block $then, Block $else): void
    {
        if ($node instanceof Not) {
            $this->condition($node->operand, $else, $then);
            return;
        }
        if ($node instanceof Logic) {
            $right = $this->newBlock();
            $this->condition($node->left, $node->and ? $right : $then, $node->and ? $else : $right);
            $this->start($right);
            $this->condition($node->right, $then, $else);
            return;
        }
        if ($node instanceof Compare) {
            $left = $this->operand($node->left, [$node->right]);
            $this->end(new BranchCompare($node->comparison, $left, $this->value($node->right), $then, $else));
            return;
        }
        $this->end(new Branch($this->value($node), $then, $else));
    }

    /** Where the value is. For a variable that is the variable itself. */
    private function value(Expression $node): int
    {
        if ($node instanceof Name) {
            return $this->variables[$node->name];
        }
        $result = $this->allocate();
        $this->into($result, $node);

        return $result;
    }

    private function into(int $result, Expression $node): void
    {
        if ($node instanceof Integer) {
            $this->add(new Constant($result, $node->value));
        } elseif ($node instanceof Boolean) {
            $this->add(new Constant($result, (int) $node->value));
        } elseif ($node instanceof Name) {
            $this->add(new Copy($result, $this->variables[$node->name]));
        } elseif ($node instanceof Negate) {
            $operand = $this->value($node->operand);
            $this->add(new Calculate($result, Operator::Subtract, $this->constant(0), $operand, $node->position));
        } elseif ($node instanceof Binary) {
            $left = $this->operand($node->left, [$node->right]);
            $this->add(new Calculate($result, $node->operator, $left, $this->value($node->right), $node->position));
        } elseif ($node instanceof Compare) {
            $left = $this->operand($node->left, [$node->right]);
            $this->add(new Ir\Compare($result, $node->comparison, $left, $this->value($node->right)));
        } elseif ($node instanceof Not || $node instanceof Logic) {
            $this->truth($result, $node);
        } elseif ($node instanceof Ast\Call) {
            $this->call($node, $result);
        } elseif ($node instanceof IfElse) {
            // Not straight into a variable, which the condition or a branch may still read.
            $value = $this->allocate();
            $this->if($node, $value);
            $this->add(new Copy($result, $value));
        } else {
            throw new \LogicException('No IR for ' . $node::class);
        }
    }

    private function truth(int $result, Expression $node): void
    {
        $yes = $this->newBlock();
        $no = $this->newBlock();
        $after = $this->newBlock();
        $this->condition($node, $yes, $no);
        foreach ([[$yes, 1], [$no, 0]] as [$block, $value]) {
            $this->start($block);
            $this->add(new Constant($result, $value));
            $this->end(new Jump($after));
        }
        $this->start($after);
    }

    private function call(Ast\Call $node, ?int $result): void
    {
        if ($node->function === 'print') {
            $this->add(new PrintValue($this->value($node->arguments[0]), $this->program->types[$node->arguments[0]]));
            return;
        }
        $arguments = [];
        foreach ($node->arguments as $index => $argument) {
            $arguments[] = $this->operand($argument, array_slice($node->arguments, $index + 1));
        }
        $this->add(new Ir\Call($result, $node->function, $arguments));
    }

    /** @param list<Expression> $later What is worked out before this value is used. */
    private function operand(Expression $node, array $later): int
    {
        $value = $this->value($node);

        return $node instanceof Name ? $this->read($value, $later) : $value;
    }

    /**
     * In `x + if a { x = 1 ... }` the left side is x as it was before.
     *
     * @param list<Expression> $later
     */
    private function read(int $variable, array $later): int
    {
        if (!array_any($later, self::hasBlock(...))) {
            return $variable;
        }
        $copy = $this->allocate();
        $this->add(new Copy($copy, $variable));

        return $copy;
    }

    /** Only a block can change a variable in the middle of an expression. */
    private static function hasBlock(Expression $node): bool
    {
        return match (true) {
            $node instanceof IfElse => true,
            $node instanceof Negate, $node instanceof Not => self::hasBlock($node->operand),
            $node instanceof Binary, $node instanceof Compare, $node instanceof Logic
                => self::hasBlock($node->left) || self::hasBlock($node->right),
            $node instanceof Ast\Call => array_any($node->arguments, self::hasBlock(...)),
            default => false,
        };
    }

    private function constant(int $value): int
    {
        $result = $this->allocate();
        $this->add(new Constant($result, $value));

        return $result;
    }

    private function allocate(): int
    {
        $value = $this->next++;
        $this->routine->values = max($this->routine->values, $this->next);

        return $value;
    }

    private function newBlock(): Block
    {
        return new Block($this->blocks++);
    }

    private function start(Block $block): void
    {
        $this->routine->blocks[] = $block;
        $this->block = $block;
    }

    private function add(Step $step): void
    {
        $this->block->steps[] = $step;
    }

    /** The first ending counts: after a `return` nothing else of the block runs. */
    private function end(Ending $ending): void
    {
        $this->block->ending ??= $ending;
    }
}
