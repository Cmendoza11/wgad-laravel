<?php

namespace App\Http\Filters\V1;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use ReflectionMethod;
use Throwable;

/**
 * Base class of the API filters: turns query-string parameters into query conditions. ?status=pending calls the
 * child class's status('pending'); a parameter without a matching public filter method is ignored.
 * Conventions: a comma means a list or a range (status=pending,finished; createdAt=from,to), * is a text wildcard.
 */
abstract class QueryFilter
{
    /** @var Builder<Model> */
    protected Builder $builder;

    /**
     * Columns a client may sort by: a public name, or 'publicName' => 'real_column'. Child classes fill this in;
     * anything else in ?sort= is ignored, so client text never reaches orderBy().
     *
     * @var array<int|string, string>
     */
    protected array $sortable = [];

    public function __construct(protected Request $request) {}

    /**
     * @template TBuilder of Builder
     *
     * @param  TBuilder  $builder
     * @return TBuilder
     */
    public function apply(Builder $builder): Builder
    {
        $this->builder = $builder;

        foreach ($this->request->query() as $key => $value) {
            // Only plain text values, and only public filter methods of the child class: a client can never call
            // apply(), the constructor or a helper by naming it in the URL.
            if (is_string($value) && is_string($key) && $this->isFilter($key)) {
                $this->$key($value);
            }
        }

        $sort = $this->request->query('sort');
        if (is_string($sort)) {
            $this->sort($sort);
        }

        return $builder;
    }

    /**
     * ?sort=title (ascending), ?sort=-submittedAt (a leading minus is descending), ?sort=status,title (several columns).
     */
    protected function sort(string $value): void
    {
        foreach ($this->list($value) as $attribute) {
            $direction = str_starts_with($attribute, '-') ? 'desc' : 'asc';
            $attribute = ltrim($attribute, '-');

            $column = $this->sortableColumn($attribute);
            if ($column !== null) {
                $this->builder->orderBy($column, $direction);
            }
        }
    }

    /**
     * The real column for a public sort name, or null when it is not on the $sortable whitelist.
     */
    private function sortableColumn(string $attribute): ?string
    {
        foreach ($this->sortable as $publicName => $column) {
            if ($attribute === (is_string($publicName) ? $publicName : $column)) {
                return $column;
            }
        }

        return null;
    }

    private function isFilter(string $name): bool
    {
        if (! method_exists($this, $name)) {
            return false;
        }

        $method = new ReflectionMethod($this, $name);

        return $method->isPublic() && ! $method->isStatic() && $method->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * @return list<string>
     */
    protected function list(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), fn (string $item) => $item !== ''));
    }

    /**
     * ?column=*text* : the * wildcard becomes SQL's %. The value is a bound parameter, never part of the SQL text.
     */
    protected function whereLike(string $column, string $value): void
    {
        $this->builder->where($column, 'like', str_replace('*', '%', $value));
    }

    /**
     * ?column=2026-08-19 (that day) or ?column=2026-08-01,2026-08-31 (from the start of the first day to the end of
     * the last). A value that is not a date is ignored.
     */
    protected function whereDateRange(string $column, string $value): void
    {
        try {
            $dates = array_map(fn (string $date) => CarbonImmutable::parse($date), $this->list($value));
        } catch (Throwable) {
            return;
        }

        if ($dates === []) {
            return;
        }

        $this->builder->whereBetween($column, [$dates[0]->startOfDay(), end($dates)->endOfDay()]);
    }
}
