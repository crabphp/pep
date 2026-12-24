<?php

declare(strict_types=1);

namespace Ceb;

use Ceb\Ast\Assignment;
use Ceb\Ast\Binary;
use Ceb\Ast\Boolean;
use Ceb\Ast\Compare;
use Ceb\Ast\Declaration;
use Ceb\Ast\Expression;
use Ceb\Ast\Field;
use Ceb\Ast\ForItem;
use Ceb\Ast\ForRange;
use Ceb\Ast\FunctionDeclaration;
use Ceb\Ast\IfElse;
use Ceb\Ast\Integer;
use Ceb\Ast\Item;
use Ceb\Ast\Leave;
use Ceb\Ast\ListOf;
use Ceb\Ast\Logic;
use Ceb\Ast\MethodCall;
use Ceb\Ast\Name;
use Ceb\Ast\Negate;
use Ceb\Ast\Node;
use Ceb\Ast\Not;
use Ceb\Ast\ReturnResult;
use Ceb\Ast\StructDeclaration;
use Ceb\Ast\StructOf;
use Ceb\Ast\Text;
use Ceb\Ast\WhileLoop;
use Ceb\Ir\AddressOf;
use Ceb\Ir\Block;
use Ceb\Ir\Branch;
use Ceb\Ir\BranchCompare;
use Ceb\Ir\Build;
use Ceb\Ir\Calculate;
use Ceb\Ir\Constant;
use Ceb\Ir\Copy;
use Ceb\Ir\Ending;
use Ceb\Ir\Jump;
use Ceb\Ir\Load;
use Ceb\Ir\LoadItem;
use Ceb\Ir\Mark;
use Ceb\Ir\PrintValue;
use Ceb\Ir\Release;
use Ceb\Ir\ReturnValue;
use Ceb\Ir\Routine;
use Ceb\Ir\StaticText;
use Ceb\Ir\Step;
use Ceb\Ir\Store;

/** A checked tree to IR. */
final class Lowering
{
    /** The script's own name, which no function can have. */
    public const string SCRIPT = '';

    private Routine $routine;
    private Block $block;

    /** How many blocks there are, over all routines. */
    private int $blocks = 0;

    /** The next free place on the stack. */
    private int $next = 0;

    /** @var array<string, int> The checker made sure that names do not hide each other. */
    private array $variables = [];

    /** @var list<int> The variables with owned memory that exist here, in order. */
    private array $owned = [];

    /** @var list<array{Block, Block, int}> For each loop, where `continue` and `break` go, and how many of $owned are outside it. */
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
        $this->next = 0;
        $this->loops = $this->owned = $this->variables = [];
        $this->start($this->newBlock());

        $signature = $this->program->functions[$name] ?? null;
        $this->routine->parameters = count($parameters);
        foreach ($parameters as $index => $parameter) {
            $this->variables[$parameter] = $this->allocate($signature?->parameters[$index] ?? throw new \LogicException());
        }
        if ($name !== self::SCRIPT && $name[0] !== '@') {
            $this->routine->mark = $this->mark();
        }
        $result = $signature !== null && $signature->result->hasValue() ? $this->allocate($signature->result) : null;
        $this->block($body, $result);
        $this->leave($result);

        return $this->routine;
    }

    /** @param ?int $result Where the value of the block goes, if it is wanted. */
    private function block(Ast\Block $block, ?int $result): void
    {
        $last = count($block->statements) - 1;
        $free = $this->next;
        $outside = count($this->owned);
        foreach ($block->statements as $index => $statement) {
            $this->statement($statement, $index === $last ? $result : null);
        }
        $this->free($outside);
        array_splice($this->owned, $outside);
        $this->next = $free;
    }

    /** Frees the variables after the first $outside, the newest first. They still exist for the code after this. */
    private function free(int $outside): void
    {
        for ($index = count($this->owned) - 1; $index >= $outside; $index--) {
            $variable = $this->owned[$index];
            $this->add(new Ir\Call(null, Runtime::free($this->routine->types[$variable]), [$variable], $variable));
        }
    }

    /** Every way out of a function: the result is saved first, and only then is its memory given back. */
    private function leave(?int $result): void
    {
        $mark = $this->routine->mark;
        if ($mark === null) {
            $this->free(0);
        } elseif ($result !== null && $this->routine->types[$result]->isInMemory()) {
            $start = $this->allocate(Type::int());
            $this->add(new Ir\Call($start, '@begin_result', [$mark]));
            $saved = $this->allocate($this->routine->types[$result]);
            $this->add(new Ir\Call($saved, Runtime::save($this->routine->types[$result]), [$result]));
            $this->free(0);
            $this->add(new Ir\Call(null, '@end_result', [$mark, $start]));
            $result = $saved;
        } else {
            $this->free(0);
            $this->add(new Release($mark));
        }
        $this->end(new ReturnValue($result));
    }

    private function mark(): int
    {
        $mark = $this->allocate(Type::int());
        $this->add(new Mark($mark));

        return $mark;
    }

    private function statement(Node $node, ?int $result): void
    {
        $free = $this->next;
        if ($node instanceof Declaration) {
            // The variable takes the first free place, and what its own line needed after that is free again.
            $type = $this->type($node->value);
            $variable = $this->allocate($type);
            $free = $this->next;
            if ($node->changes && $type->isInMemory()) {
                $this->add(new Ir\Call($variable, Runtime::keep($type), [$this->value($node->value)]));
                $this->routine->owners[$variable] = true;
                $this->owned[] = $variable;
            } else {
                $this->into($variable, $node->value);
            }
            $this->variables[$node->name] = $variable;
            // Text and lists that a `let` holds stay in scratch memory, but nothing on the stack has to.
            $this->next = $free;
            return;
        }

        if ($node instanceof IfElse) {
            $this->if($node, $result);
        } elseif ($node instanceof MethodCall && $node->method === 'push') {
            $this->push($node);
        } elseif ($node instanceof Expression) {
            if ($result !== null && $this->type($node)->hasValue()) {
                $this->into($result, $node);
            } elseif ($node instanceof MethodCall) {
                $this->value($node);
            } else {
                $this->call($node instanceof Ast\Call ? $node : throw new \LogicException('An unused value got through.'), null);
            }
        } elseif ($node instanceof Assignment) {
            $this->assignment($node);
        } elseif ($node instanceof WhileLoop) {
            $this->while($node);
        } elseif ($node instanceof ForRange) {
            $this->for($node);
        } elseif ($node instanceof ForItem) {
            $this->forItem($node);
        } elseif ($node instanceof Leave) {
            [$continue, $break, $outside] = $this->loops[count($this->loops) - 1];
            $this->free($outside);
            $this->end(new Jump($node->loop ? $break : $continue));
        } elseif ($node instanceof ReturnResult) {
            $this->leave($node->value === null ? null : $this->value($node->value));
        } elseif (!$node instanceof FunctionDeclaration && !$node instanceof StructDeclaration) {
            throw new \LogicException('No IR for ' . $node::class);
        }
        $this->next = $free;
    }

    private function assignment(Assignment $node): void
    {
        $type = $this->type($node->target);
        if ($node->target instanceof Name && !$type->isInMemory()) {
            $variable = $this->variables[$node->target->name];
            if ($node->operator === null) {
                $this->into($variable, $node->value);
                return;
            }
            $before = $this->read($variable, [$node->value]);
            $this->add(new Calculate($variable, $node->operator, $before, $this->value($node->value), $node->position));
            return;
        }

        [$variable, $path] = $this->path($node->target, [$node->value]);
        $added = $node->operator === null && $type === Type::string() ? $this->addedTo($node) : null;
        if ($added !== null) {
            $value = $this->allocate($type);
            $this->join($value, $added);
            $this->add(new Ir\Call(null, '@append', [$this->address($variable, $path), $value], $variable));
            return;
        }
        $value = $this->value($node->value);
        if (!$type->isInMemory()) {
            $address = $this->address($variable, $path);
            if ($node->operator !== null) {
                $before = $this->allocate($type);
                $this->add(new Load($before, $address, 0));
                $after = $this->allocate($type);
                $this->add(new Calculate($after, $node->operator, $before, $value, $node->position));
                $value = $after;
            }
            $this->add(new Store($address, $value, $variable));
        } elseif ($node->operator !== null) {
            $this->add(new Ir\Call(null, '@append', [$this->address($variable, $path), $value], $variable));
        } else {
            $this->replace($variable, $path, $value, $type);
        }
    }

    /**
     * In `s = s + a + b`, what comes after the first `s`, so that s can grow in place.
     *
     * @return ?list<string|Expression>
     */
    private function addedTo(Assignment $node): ?array
    {
        if (!$node->target instanceof Name || !$node->value instanceof Binary) {
            return null;
        }
        $parts = $this->texts($node->value);
        $first = array_shift($parts);

        // A block among the rest could change s, and what counts is s as it was before.
        return $first instanceof Name && $first->name === $node->target->name && !self::hasBlock($node->value) ? $parts : null;
    }

    /**
     * The new value is complete before the old one is freed.
     *
     * @param list<int|array{int, Position}> $path
     */
    private function replace(int $variable, array $path, int $value, Type $type): void
    {
        $kept = $this->allocate(Type::int());
        $this->add(new Ir\Call($kept, Runtime::keep($type), [$value]));
        $old = $this->allocate(Type::int());
        $address = $this->address($variable, $path);
        $this->add(new Load($old, $address, 0));
        $this->add(new Store($address, $kept, $variable));
        $this->add(new Ir\Call(null, Runtime::free($type), [$old], $variable));
    }

    private function push(MethodCall $node): void
    {
        $type = $this->type($node->arguments[0]);
        [$variable, $path] = $this->path($node->object, $node->arguments);
        $value = $this->value($node->arguments[0]);
        if ($type->isInMemory()) {
            $kept = $this->allocate(Type::int());
            $this->add(new Ir\Call($kept, Runtime::keep($type), [$value]));
            $value = $kept;
        }
        $this->add(new Ir\Call(null, '@push', [$this->address($variable, $path), $value], $variable));
    }

    /**
     * The variable that something is in, and the way there.
     *
     * @param list<Expression> $later What is worked out after the indexes.
     * @return array{int, list<int|array{int, Position}>}
     */
    private function path(Expression $node, array $later): array
    {
        if ($node instanceof Name) {
            return [$this->variables[$node->name], []];
        }
        if ($node instanceof Field) {
            [$variable, $path] = $this->path($node->object, $later);
            $path[] = $this->fieldNumber($node);
            return [$variable, $path];
        }
        if (!$node instanceof Item) {
            throw new \LogicException('This cannot change: ' . $node::class);
        }
        [$variable, $path] = $this->path($node->list, [$node->index, ...$later]);
        $path[] = [$this->operand($node->index, $later), $node->position];

        return [$variable, $path];
    }

    /** @param list<int|array{int, Position}> $path */
    private function address(int $variable, array $path): int
    {
        $address = $this->allocate(Type::int());
        $this->add(new AddressOf($address, $variable, $path));

        return $address;
    }

    private function fieldNumber(Field $node): int
    {
        return (int) array_search($node->name, array_keys($this->type($node->object)->fields), true);
    }

    private function while(WhileLoop $node): void
    {
        $test = $this->newBlock();
        $body = $this->newBlock();
        $after = $this->newBlock();
        $mark = $this->beginLoop($test);
        $this->condition($node->condition, $body, $after);
        $this->loop($body, $node->body, $test, $after);
        $this->end(new Jump($test));
        $this->endLoop($mark, $after);
    }

    private function for(ForRange $node): void
    {
        $counter = $this->allocate(Type::int());
        $this->into($counter, $node->from);
        $to = $this->allocate(Type::int());
        $this->into($to, $node->to);
        $this->variables[$node->name] = $counter;
        $this->count($counter, $to, $node->body, $node->position);
    }

    private function forItem(ForItem $node): void
    {
        $type = $this->type($node->list);
        $list = $this->allocate($type);
        $this->into($list, $node->list);
        $counter = $this->constant(0);
        $length = $this->allocate(Type::int());
        $this->add(new Load($length, $list, 8));
        $item = $this->allocate($type->item ?? throw new \LogicException());
        $this->variables[$node->name] = $item;
        $this->count($counter, $length, $node->body, $node->position, new LoadItem($item, $list, $counter, null));
    }

    /** A loop from $counter up to $to. */
    private function count(int $counter, int $to, Ast\Block $body, Position $position, ?Step $first = null): void
    {
        $test = $this->newBlock();
        $start = $this->newBlock();
        $step = $this->newBlock();
        $after = $this->newBlock();
        $mark = $this->beginLoop($test);
        $this->end(new BranchCompare(Comparison::Less, $counter, $to, $start, $after));
        $this->loop($start, $body, $step, $after, $first);
        $this->end(new Jump($step));
        $this->start($step);
        // Cannot overflow: the counter is below the end of the range.
        $this->add(new Calculate($counter, Operator::Add, $counter, $this->constant(1), $position));
        $this->end(new Jump($test));
        $this->endLoop($mark, $after);
    }

    /** What a round makes in scratch memory is given back before the next test. */
    private function beginLoop(Block $test): int
    {
        $mark = $this->mark();
        $this->end(new Jump($test));
        $this->routine->loops[] = [$mark, count($this->routine->blocks), PHP_INT_MAX];
        $this->start($test);
        $this->add(new Release($mark));

        return $mark;
    }

    private function endLoop(int $mark, Block $after): void
    {
        foreach ($this->routine->loops as $index => [$other]) {
            if ($other === $mark) {
                $this->routine->loops[$index][2] = count($this->routine->blocks);
            }
        }
        $this->start($after);
        $this->add(new Release($mark));
    }

    private function loop(Block $start, Ast\Block $body, Block $continue, Block $break, ?Step $first = null): void
    {
        $this->start($start);
        if ($first !== null) {
            $this->add($first);
        }
        $this->loops[] = [$continue, $break, count($this->owned)];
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
        if ($node instanceof Compare && $this->type($node->left) !== Type::string()) {
            $left = $this->operand($node->left, [$node->right]);
            $this->end(new BranchCompare($node->comparison, $left, $this->value($node->right), $then, $else));
            return;
        }
        $this->end(new Branch($this->value($node), $then, $else));
    }

    /** Where the value is. For a variable that is the variable itself. */
    private function value(Expression $node): int
    {
        if ($node instanceof Name && !isset($this->routine->owners[$this->variables[$node->name]])) {
            return $this->variables[$node->name];
        }
        $result = $this->allocate($this->type($node));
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
        } elseif ($node instanceof Text || ($node instanceof Binary && $this->type($node) === Type::string())) {
            $this->join($result, $this->texts($node));
        } elseif ($node instanceof ListOf) {
            $this->add(new Build($result, true, $this->operands($node->items)));
        } elseif ($node instanceof StructOf) {
            $this->structOf($result, $node);
        } elseif ($node instanceof Field) {
            $offset = $this->type($node->object)->isStruct ? 8 * $this->fieldNumber($node) : 8;
            $this->add(new Load($result, $this->value($node->object), $offset));
        } elseif ($node instanceof Item) {
            $list = $this->value($node->list);
            $this->add(new LoadItem($result, $list, $this->value($node->index), $node->position));
        } elseif ($node instanceof MethodCall) {
            $text = $this->value($node->object);
            $this->add(new Ir\Call($result, "@{$node->method}", [$text, $this->value($node->arguments[0])]));
        } elseif ($node instanceof Compare && $this->type($node->left) === Type::string()) {
            $left = $this->value($node->left);
            $same = $this->allocate(Type::int());
            $this->add(new Ir\Call($same, '@same_text', [$left, $this->value($node->right)]));
            $wanted = $this->constant($node->comparison === Comparison::Equal ? 1 : 0);
            $this->add(new Ir\Compare($result, Comparison::Equal, $same, $wanted));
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
            $value = $this->allocate($this->type($node));
            $this->if($node, $value);
            $this->add(new Copy($result, $value));
        } else {
            throw new \LogicException('No IR for ' . $node::class);
        }
    }

    /**
     * The pieces of a text, with `a + b + c` as three.
     *
     * @return list<string|Expression>
     */
    private function texts(Expression $node): array
    {
        if ($node instanceof Text) {
            $parts = [];
            foreach ($node->parts as $part) {
                array_push($parts, ...(is_string($part) ? [$part] : $this->texts($part)));
            }
            return $parts;
        }
        if ($node instanceof Binary && $this->type($node) === Type::string()) {
            return [...$this->texts($node->left), ...$this->texts($node->right)];
        }

        return [$node];
    }

    /** @param list<string|Expression> $parts */
    private function join(int $result, array $parts): void
    {
        $texts = [];
        foreach ($parts as $part) {
            if (is_string($part)) {
                $text = $this->allocate(Type::string());
                $this->add(new StaticText($text, $part));
                $texts[] = $text;
                continue;
            }
            $value = $this->value($part);
            $type = $this->type($part);
            if ($type !== Type::string()) {
                $text = $this->allocate(Type::string());
                $type === Type::int() ? $this->add(new Ir\Call($text, '@int_text', [$value])) : $this->boolText($text, $value);
                $value = $text;
            }
            $texts[] = $value;
        }
        if (count($texts) < 2) {
            $this->add($texts === [] ? new StaticText($result, '') : new Copy($result, $texts[0]));
            return;
        }
        $joined = $this->allocate(Type::string());
        $this->add(new Ir\Call($joined, '@join', [$texts[0], $texts[1]]));
        foreach (array_slice($texts, 2) as $text) {
            // The joined text is the last thing in scratch memory, so it grows in place.
            $this->add(new Ir\Call(null, '@extend', [$joined, $text]));
        }
        $this->add(new Copy($result, $joined));
    }

    private function boolText(int $result, int $value): void
    {
        $blocks = ['true' => $this->newBlock(), 'false' => $this->newBlock()];
        $after = $this->newBlock();
        $this->end(new Branch($value, $blocks['true'], $blocks['false']));
        foreach ($blocks as $text => $block) {
            $this->start($block);
            $this->add(new StaticText($result, $text));
            $this->end(new Jump($after));
        }
        $this->start($after);
    }

    private function structOf(int $result, StructOf $node): void
    {
        $type = $this->type($node);
        // In the order they are written, then the defaults.
        $given = $this->operands(array_column($node->fields, 2));
        $values = array_combine(array_column($node->fields, 1), $given);
        $ordered = [];
        foreach ($type->fields as $name => $field) {
            $ordered[] = $values[$name] ?? $this->value($field['default'] ?? throw new \LogicException());
        }
        $this->add(new Build($result, false, $ordered));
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
        $this->add(new Ir\Call($result, $node->function, $this->operands($node->arguments)));
    }

    private function type(Expression $node): Type
    {
        return $this->program->types[$node];
    }

    /**
     * @param list<Expression> $nodes
     * @return list<int>
     */
    private function operands(array $nodes): array
    {
        $values = [];
        foreach ($nodes as $index => $node) {
            $values[] = $this->operand($node, array_slice($nodes, $index + 1));
        }

        return $values;
    }

    /** @param list<Expression> $later What is worked out before this value is used. */
    private function operand(Expression $node, array $later): int
    {
        $value = $this->value($node);

        // What is in memory is the memory pass's work.
        return $node instanceof Name && !$this->routine->types[$value]->isInMemory() ? $this->read($value, $later) : $value;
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
        $copy = $this->allocate($this->routine->types[$variable]);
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
            $node instanceof MethodCall => self::hasBlock($node->object) || array_any($node->arguments, self::hasBlock(...)),
            $node instanceof Field => self::hasBlock($node->object),
            $node instanceof Item => self::hasBlock($node->list) || self::hasBlock($node->index),
            $node instanceof ListOf => array_any($node->items, self::hasBlock(...)),
            $node instanceof StructOf => array_any(array_column($node->fields, 2), self::hasBlock(...)),
            $node instanceof Text => array_any($node->parts, static fn(string|Expression $part): bool => !is_string($part) && self::hasBlock($part)),
            default => false,
        };
    }

    private function constant(int $value): int
    {
        $result = $this->allocate(Type::int());
        $this->add(new Constant($result, $value));

        return $result;
    }

    private function allocate(Type $type): int
    {
        $this->routine->types[] = $type;
        $this->routine->places[] = $this->next++;
        $this->routine->size = max($this->routine->size, $this->next);

        return count($this->routine->types) - 1;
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
