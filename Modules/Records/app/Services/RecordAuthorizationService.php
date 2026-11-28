<?php

namespace Modules\Records\app\Services;

use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * Collection-level authorization for record routes.
 *
 * Record policies are typed on the dashboard User, so a session-token principal — which
 * has no User — was denied by the Gate for every record action, reads included. This
 * service is the app-user half of that decision (FIX-02), extended with the per-collection
 * gate (FIX-02B) and, for key principals, the public-key gate (FIX-02B.1).
 *
 * Dashboard principals and secret keys keep going through the existing policies untouched.
 *
 * Mirrors FileAuthorizationService, which already covers the same ground for files.
 */
class RecordAuthorizationService
{
    public function __construct(
        protected AppKeyCapabilityRegistry $keyCapabilities,
    ) {}

    public function canList(PrincipalDTO $principal, App $app, Collection $collection): bool
    {
        return $this->collectionAllows($principal, $app, $collection, 'read');
    }

    public function canCreate(PrincipalDTO $principal, App $app, Collection $collection): bool
    {
        return $this->collectionAllows($principal, $app, $collection, 'create');
    }

    public function canRead(PrincipalDTO $principal, App $app, Collection $collection, Record $record): bool
    {
        if (! $this->collectionAllows($principal, $app, $collection, 'read')) {
            return false;
        }

        if ($record->app_id !== $app->id || $record->collection_id !== $collection->id) {
            return false;
        }

        return $record->canPrincipalRead($principal, $app);
    }

    public function canUpdate(PrincipalDTO $principal, App $app, Collection $collection, Record $record): bool
    {
        if (! $this->collectionAllows($principal, $app, $collection, 'update')) {
            return false;
        }

        if ($record->app_id !== $app->id || $record->collection_id !== $collection->id) {
            return false;
        }

        return $record->canPrincipalWrite($principal, $app);
    }

    public function canDelete(PrincipalDTO $principal, App $app, Collection $collection, Record $record): bool
    {
        if (! $this->collectionAllows($principal, $app, $collection, 'delete')) {
            return false;
        }

        if ($record->app_id !== $app->id || $record->collection_id !== $collection->id) {
            return false;
        }

        return $record->canPrincipalWrite($principal, $app);
    }

    /**
     * The collection gate, applied before any record or field ACL.
     *
     * A collection is server-only until its owner names the actions app users may take
     * on it, so this is what stops an end user with a valid session from reading or
     * writing tables the application never meant to expose — entitlements, prices,
     * audit logs. It also re-checks tenancy: the collection must belong to the app in
     * the route, and the principal must be scoped to that same app.
     */
    protected function collectionAllows(
        PrincipalDTO $principal,
        App $app,
        Collection $collection,
        string $action,
    ): bool {
        if (! $this->isScopedAppUser($principal, $app)) {
            return false;
        }

        if ($collection->app_id !== $app->id) {
            return false;
        }

        return $collection->appUserCan($action);
    }

    /**
     * Whether a key principal may read this specific record.
     *
     * Gate::before grants a key principal by route capability alone, so the record ACL is
     * never consulted on the single-record routes. `RecordService::filterByAcl` already
     * restricts keys on the listing route to records carrying no read ACL; this is the
     * same rule, so that `show` cannot return what `index` deliberately hides. A key that
     * reads every record of its app (keyReadsEveryRecord) is the exception on both routes.
     */
    public function canKeyRead(PrincipalDTO $principal, App $app, Collection $collection, Record $record): bool
    {
        if ($principal->isMasterKey) {
            return true;
        }

        if (! $this->keyMayReadCollection($principal, $app, $collection)) {
            return false;
        }

        if ($record->app_id !== $app->id || $record->collection_id !== $collection->id) {
            return false;
        }

        if ($this->keyReadsEveryRecord($principal, $app)) {
            return true;
        }

        $acl = $record->acl;

        return empty($acl) || ! isset($acl['read']);
    }

    /**
     * A7: whether a key reads every record of this app, whatever the record's read ACL.
     *
     * The master key does. So does a secret (server) key of this app that holds both
     * `records.read` and `records.update`. Gate::before already lets such a key overwrite
     * or delete any record of its app without consulting the ACL, and the update response
     * returns the record in full, so the "no `read` grant only" rule withheld nothing from
     * it: it only pushed trusted backends onto the master key, which also manages keys,
     * roles, billing and the app itself. Every other key keeps that rule: public keys, the
     * read-only `read` key, and a secret key whose scopes leave out either capability.
     *
     * Every key read path asks this one question: show (canKeyRead), the listing
     * (RecordReadScope, filterByAcl), relation includes, search and realtime.
     */
    public function keyReadsEveryRecord(PrincipalDTO $principal, App $app): bool
    {
        if ($principal->isMasterKey) {
            return true;
        }

        $appKey = $principal->appKey;

        if (! $principal->isKey() || $principal->isPublicKey() || $appKey === null
            || $principal->appId !== $app->id || $appKey->app_id !== $app->id) {
            return false;
        }

        return $this->keyCapabilities->allowsCapability($appKey, 'records.read')
            && $this->keyCapabilities->allowsCapability($appKey, 'records.update');
    }

    /**
     * The collection gate for key principals (FIX-02B.1).
     *
     * A secret key is a server credential and reaches every collection, as before. A
     * PUBLIC key type -- javascript_key, client_key, dotnet_key -- ships inside a browser
     * bundle or an app binary, so anyone can extract one; it reads a collection only
     * where the owner has said so explicitly. Without this, "server-only" meant nothing
     * for any app that issued a client key, because Gate::before authorizes a key by
     * route capability alone and server-written rows carry no ACL to fall back on.
     */
    public function keyMayReadCollection(PrincipalDTO $principal, App $app, Collection $collection): bool
    {
        if ($principal->isMasterKey) {
            return true;
        }

        if (! $principal->isKey() || $principal->appId !== $app->id || $collection->app_id !== $app->id) {
            return false;
        }

        if (! $principal->isPublicKey()) {
            return true;
        }

        return $collection->publicKeyCan('read');
    }

    /**
     * Only the creator may rewrite a record's ACL. A collaborator granted write through
     * acl.write.users must not be able to lock the owner out of their own record.
     */
    public function canChangeAcl(PrincipalDTO $principal, App $app, Collection $collection, Record $record): bool
    {
        if (! $this->collectionAllows($principal, $app, $collection, 'update')) {
            return false;
        }

        return $record->created_by !== null && $record->created_by === $principal->appUserId;
    }

    protected function isScopedAppUser(PrincipalDTO $principal, App $app): bool
    {
        return $principal->isAppUser()
            && $principal->appUserId !== null
            && $principal->appId === $app->id;
    }
}
