<?php

namespace App\Http\Filters\V1;

/**
 * The filters and sort columns allowed on the proponents and users endpoints, e.g. ?name=*cruz*&sort=name.
 */
class UserFilter extends QueryFilter
{
    protected array $sortable = [
        'name',
        'email',
        'createdAt' => 'created_at',
        'updatedAt' => 'updated_at',
    ];

    /**
     * ?id=1,2,3
     */
    public function id(string $value): void
    {
        $this->builder->whereIn('id', array_map('intval', $this->list($value)));
    }

    /**
     * ?name=*cruz*
     */
    public function name(string $value): void
    {
        $this->whereLike('name', $value);
    }

    /**
     * ?email=*@minsu.edu.ph
     */
    public function email(string $value): void
    {
        $this->whereLike('email', $value);
    }

    /**
     * ?officeId=3  or  ?officeId=3,4
     */
    public function officeId(string $value): void
    {
        $this->builder->whereIn('office_id', array_map('intval', $this->list($value)));
    }

    public function createdAt(string $value): void
    {
        $this->whereDateRange('created_at', $value);
    }

    public function updatedAt(string $value): void
    {
        $this->whereDateRange('updated_at', $value);
    }
}
