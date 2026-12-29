<?php

declare(strict_types=1);

namespace Pep;

use Pep\Ast\Call;
use Pep\Ast\Expression;
use Pep\Ast\ListOf;
use Pep\Ast\Text;

/** Many rows in one statement, `insert into customers (name, email) values ?`: what the compiler can say about them. The rest is in std/rows.pep. */
final class Rows
{
    /** Whether a text of a program has something of this in it, for Library. */
    public static function isIn(string $text): bool
    {
        // With the comments that may stand between the two: the text is looked at as it is written.
        return preg_match('/\bvalues?(?:\s|\/\*.*?\*\/|--\s[^\n]*|#[^\n]*)*\?/is', $text) === 1;
    }

    /** All of a statement without its comments and what is in quotes, or null when a part of it is only known while running. */
    public static function whole(?Expression $sql): ?string
    {
        if (!$sql instanceof Text || !array_all($sql->parts, static fn(string|Expression $part): bool => is_string($part))) {
            return null;
        }

        return (string) preg_replace('/\'(?:[^\'\\\\]++|\\\\.|\'\')*+\'|"(?:[^"\\\\]++|\\\\.|"")*+"|--(?=\s)[^\n]*|#[^\n]*|\/\*.*?\*\//s', '', implode('', $sql->parts));
    }

    /** Which value after a statement is its rows, from 0 on, or null when none is. */
    public static function place(string $sql): ?int
    {
        // Those in names in backquotes do not count.
        $sql = (string) preg_replace('/`[^`]*`/', '', $sql);

        return preg_match('/\bvalues?\s*\?/i', $sql, $found, PREG_OFFSET_CAPTURE) === 1 ? substr_count(substr($sql, 0, $found[0][1]), '?') : null;
    }

    /** @return ?list<string> The columns that the rows go into, or null when the statement does not name them. */
    public static function columns(string $sql): ?array
    {
        // `partition (p0)` names no columns.
        if (preg_match('/(\bpartition\s*)?\(([^()]*)\)\s*values?\s*\?/i', $sql, $found) !== 1 || $found[1] !== '') {
            return null;
        }

        return array_map(static fn(string $name): string => trim((string) preg_replace('/^.*\./s', '', trim($name)), " \n\r\t`"), explode(',', $found[2]));
    }

    /** Whether the values of a statement that is only known while running can have rows at this place. */
    public static function canBe(Type $type): bool
    {
        $list = $type->inner ?? $type;

        return $list->item !== null && $list->item->name !== 'mysql.Value';
    }

    /** `values (?)` with a list of rows, which is one value. */
    public static function refuseParentheses(string $sql, Expression $value, Type $type): void
    {
        $isRows = $type->item?->isStruct === true || $type->item?->item !== null;
        if ($isRows && preg_match('/\(([^()]*,[^()]*)\)\s*(values?)\s*\(\s*\?\s*\)/i', $sql, $found) === 1) {
            throw new Problem($value->position, 'For a list of rows, each with a value for every column, the `?` stands without parentheses.', "{$found[2]} ?");
        }
    }

    /**
     * What a struct in the list has to have, and how many values a list in it.
     *
     * @param \Closure(Type, Expression): void $needValue Refuses what no column can take.
     */
    public static function check(Call $node, string $sql, Expression $rows, Type $type, \Closure $needValue): void
    {
        $columns = self::columns($sql);
        $item = $type->item;
        if ($item === null || $item->name === 'mysql.Value') {
            throw new Problem($rows->position, "`values ?` takes a list of rows, each a struct or a list of values, and this is {$type->described()}.", $item === null && !$type->isStruct ? null : '[' . Habits::text($rows) . ']');
        }
        if ($item->isParameter) {
            // Looked at once it is known.
            return;
        }
        if ($item->generic === 'async.Task') {
            throw new Problem($rows->position, 'This is a piece of work, which means nothing outside of this program. `async.wait` gives its result.');
        }
        if ($item->isStruct && $item->generic !== 'json.Field') {
            if ($columns === null) {
                $names = implode(', ', array_keys($item->fields));
                throw new Problem($node->position, 'Which field goes into which column is said by their names, so write the columns.', "({$names}) values ?");
            }
            foreach ($columns as $column) {
                $field = $item->fields[$column] ?? null;
                if ($field === null) {
                    $near = Program::nearest($column, array_keys($item->fields));
                    throw new Problem($node->position, "This statement has a column `{$column}`, and `{$item->name}` has no field with that name." . ($near === null ? '' : " It has `{$near}`."));
                }
                try {
                    $needValue($field['type'], $rows);
                } catch (Problem $problem) {
                    throw new Problem($rows->position, "The field `{$column}` of `{$item->name}` cannot go into a column. {$problem->getMessage()}");
                }
            }

            return;
        }
        $needValue($item->item !== null ? $item->item : $item, $rows);
        if ($item->item === null && $columns !== null && count($columns) > 1) {
            throw new Problem($rows->position, 'This statement has ' . count($columns) . " columns, and each row here is one value, {$item->described()}. Give a list of structs or of lists.");
        }
        foreach ($rows instanceof ListOf && $columns !== null ? $rows->items : [] as $row) {
            if ($row instanceof ListOf && count($row->items) !== count($columns)) {
                throw new Problem($row->position, 'This statement has ' . count($columns) . ' columns, and this row has values for ' . count($row->items) . '.');
            }
        }
    }
}
