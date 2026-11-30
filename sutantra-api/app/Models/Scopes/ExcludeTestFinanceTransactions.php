<?php

namespace App\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * TEMPORARY isolation scope. Testing-mode journal/cash rows stay in the same
 * ledger for workflow testing but are invisible to every production balance
 * and report unless a caller explicitly opts out of this scope.
 */
final class ExcludeTestFinanceTransactions implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('is_test'), false);
    }
}
