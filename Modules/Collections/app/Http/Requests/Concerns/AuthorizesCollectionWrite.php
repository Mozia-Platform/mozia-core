<?php

namespace Modules\Collections\app\Http\Requests\Concerns;

use Illuminate\Support\Facades\Gate;
use Modules\Apps\app\Models\App;

/**
 * Creating or changing a collection is authorized before the payload is validated.
 *
 * A form request validates before the controller runs, and mozia.app-auth lets through
 * callers the controller then refuses: app users (anyone can sign up) and members
 * without app.update. Validation is not name-blind -- a relation's target_collection
 * is looked up in the app (CollectionSchemaValidator), and a name is checked for
 * uniqueness -- so answering those callers "does not exist" (422) for one name and 403
 * for another told them which server-only collections exist. They now get the 403
 * first, whatever the payload.
 *
 * The gate is the controller's own (`update` on the App: app.update for a member, the
 * route's capability for a key, everything for a super admin), so this changes who
 * sees a validation error, never who may write.
 */
trait AuthorizesCollectionWrite
{
    public function authorize(): bool
    {
        $app = $this->route('app');

        return $app instanceof App && Gate::allows('update', $app);
    }
}
