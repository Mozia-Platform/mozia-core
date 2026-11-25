<?php

namespace Modules\Collections\app\Http\Requests\Concerns;

use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rules\Unique;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * A collection name is unique within its app (`collections_app_id_name_unique`). The
 * rule compares exactly as that constraint does: case-sensitive, so "Notes" and "notes"
 * are two collections. A race this rule loses is caught in CollectionService.
 *
 * Applied only for a caller allowed to change the app's collections. A form request
 * validates before the controller authorizes, and an app user -- anyone can sign up --
 * reaches these routes. Answering them "already exists" would reveal the names of
 * server-only collections that listing hides from them; they get the controller's 403
 * instead, whatever the name.
 */
trait ValidatesUniqueCollectionName
{
    /**
     * @return array<int, Unique>
     */
    protected function uniqueCollectionNameRules(?Collection $ignore = null): array
    {
        $app = $this->route('app');

        if (! $app instanceof App || ! Gate::allows('update', $app)) {
            return [];
        }

        $rule = (new Unique('collections', 'name'))->where('app_id', $app->id);

        return [$ignore !== null ? $rule->ignore($ignore->id) : $rule];
    }
}
