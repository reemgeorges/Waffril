<?php

namespace App\Support\Search;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * WAFFRLI (2026-12-31) — SQL side of the customer name search over the stored
 * `search_text` columns (see SearchText). Column names come from the code;
 * the typed text is always bound.
 */
final class NameSearch
{
    /** Closest rows kept when only spelling mistakes match. */
    public const MAX_SIMILAR = 200;

    /** @var list<string> */
    public readonly array $words;

    private function __construct(public readonly string $term)
    {
        $this->words = SearchText::words($term);
    }

    public static function for(string $typed): self
    {
        return new self(SearchText::normalize($typed));
    }

    public function isEmpty(): bool
    {
        return $this->words === [];
    }

    /**
     * Every word matches one of the row's names, in any order. $own are the
     * names of the row itself, $others names it may also be found through; at
     * least one word must be in an own name.
     *
     * @param  list<string>  $own
     * @param  list<string>  $others
     */
    public function where(Builder $query, array $own, array $others = []): Builder
    {
        if ($this->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($match) use ($own, $others) {
            $match->where(fn ($all) => $this->anyLike($all, $own, ['%'.$this->term.'%']));
            $match->orWhere(function ($all) use ($own, $others) {
                foreach ($this->words as $word) {
                    $all->where(fn ($q) => $this->anyLike($q, [...$own, ...$others], $this->wordPatterns($word)));
                }
                if ($others !== []) {
                    $all->where(function ($some) use ($own) {
                        foreach ($this->words as $word) {
                            $some->orWhere(fn ($q) => $this->anyLike($q, $own, $this->wordPatterns($word)));
                        }
                    });
                }
            });
        });
    }

    /**
     * Exact name, name begins with the text, a word begins with it, contains
     * it, then its words apart.
     *
     * @param  list<string>  $columns
     */
    public function order(Builder $query, array $columns): Builder
    {
        $cases = '';
        $bindings = [];
        $tiers = [['%|'.$this->term.'|%'], ['%|'.$this->term.'%'], ['% '.$this->term.'%'], ['%'.$this->term.'%']];
        foreach ($tiers as $rank => $patterns) {
            $cases .= ' WHEN '.implode(' OR ', array_map(fn ($column) => $column.' LIKE ?', $columns)).' THEN '.$rank;
            $bindings = [...$bindings, ...array_fill(0, count($columns), $patterns[0])];
        }

        return $query->orderByRaw('CASE'.$cases.' ELSE '.count($tiers).' END', $bindings);
    }

    /**
     * Rows a customer may have meant, by row id: every word is found with at
     * most SearchText::allowedMistakes() wrong letters. Fewest mistakes first.
     *
     * @param  iterable<object{id: int|string, own: ?string, other: ?string}>  $rows
     * @return array<int, list<int>> mistakes => row ids
     */
    public function similar(iterable $rows): array
    {
        if ($this->isEmpty() || max(array_map(SearchText::allowedMistakes(...), $this->words)) === 0) {
            return [];
        }
        $found = [];
        $known = [];
        foreach ($rows as $row) {
            $key = $row->own."\n".$row->other;
            $known[$key] ??= $this->mistakesIn($row->own, $row->other) ?? -1;
            if ($known[$key] >= 0) {
                $found[(int) $row->id] = $known[$key];
            }
        }
        asort($found);
        $groups = [];
        foreach (array_slice($found, 0, self::MAX_SIMILAR, true) as $id => $mistakes) {
            $groups[$mistakes][] = $id;
        }

        return $groups;
    }

    /** @param  array<int, list<int>>  $groups  from similar(): integer ids of the server, never user text */
    public static function whereSimilar(Builder $query, string $idColumn, array $groups): Builder
    {
        if ($groups === []) {
            return $query->whereRaw('1 = 0');
        }
        $query->whereIn($idColumn, array_merge(...array_values($groups)));
        $cases = '';
        foreach ($groups as $mistakes => $ids) {
            $cases .= sprintf(' WHEN %s IN (%s) THEN %d', $idColumn, implode(',', array_map('intval', $ids)), $mistakes);
        }

        return $query->orderByRaw('CASE'.$cases.' ELSE 99 END');
    }

    private function mistakesIn(?string $own, ?string $other): ?int
    {
        $total = 0;
        $ownWord = false;
        foreach ($this->words as $word) {
            $inOwn = SearchText::mistakes($word, $own);
            $inOther = SearchText::mistakes($word, $other);
            if ($inOwn === null && $inOther === null) {
                return null;
            }
            $ownWord = $ownWord || $inOwn !== null;
            $total += min($inOwn ?? PHP_INT_MAX, $inOther ?? PHP_INT_MAX);
        }

        return $ownWord ? $total : null;
    }

    /** One or two letters must begin a word (among several words); longer ones may be anywhere. */
    private function wordPatterns(string $word): array
    {
        return count($this->words) > 1 && mb_strlen($word) < 3
            ? ['%|'.$word.'%', '% '.$word.'%']
            : ['%'.$word.'%'];
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $patterns
     */
    private function anyLike(Builder $query, array $columns, array $patterns): void
    {
        foreach ($columns as $column) {
            foreach ($patterns as $pattern) {
                $query->orWhere($column, 'like', $pattern);
            }
        }
    }
}
