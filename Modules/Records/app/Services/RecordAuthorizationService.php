<?php

namespace Modules\Records\app\Services;

use App\Models\User;
use App\Support\PrincipalDTO;
use App\Support\Security\AppKeyCapabilityRegistry;
use Illuminate\Support\Facades\Gate;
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

        // ADR 0001 — single-record read is policy-aware for app users on inheriting collections,
        // and a malformed policy fails closed. Non-policy collections keep today's per-record rule.
        $policy = $collection->accessPolicy();
        if ($policy->isDeny() && ! $principal->isMasterKey) {
            return false;
        }
        if ($principal->isAppUser() && $policy->hasParent()) {
            return app(\App\Support\Access\RecordAccess::class)
                ->canRead($record, $collection, $principal, $app, new \App\Support\Access\ParentAccessCache);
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

        if (! $this->passesParentWriteGate($principal, $app, $collection, $record)) {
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

        if (! $this->passesParentWriteGate($principal, $app, $collection, $record)) {
            return false;
        }

        return $record->canPrincipalWrite($principal, $app);
    }

    /**
     * ADR 0001 §2.5 — a write (update/delete) on an inheriting child additionally requires the
     * app user to currently hold parent-derived read (so a removed member can no longer edit or
     * delete even their own messages). A malformed policy fails closed. Non-inheriting collections
     * and non-app-user principals are unaffected.
     */
    protected function passesParentWriteGate(PrincipalDTO $principal, App $app, Collection $collection, Record $record): bool
    {
        $policy = $collection->accessPolicy();
        if ($policy->isDeny() && ! $principal->isMasterKey) {
            return false;
        }
        if ($principal->isAppUser() && $policy->hasParent()) {
            return app(\App\Support\Access\RecordAccess::class)
                ->canRead($record, $collection, $principal, $app, new \App\Support\Access\ParentAccessCache);
        }

        return true;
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
     * same rule, so that `show` cannot return what `index` deliberately hides.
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

        $acl = $record->acl;

        return empty($acl) || ! isset($acl['read']);
    }

    /**
     * Whether a principal that has just written this record may read it back, answered
     * exactly as `GET .../records/{record}` would answer it (A3).
     *
     * A write is authorized on its own terms: a writer key by route capability alone, an
     * app user by the collection's `create`/`update` gate and `acl.write`, a dashboard
     * member by `RecordPolicy::create`/`update`. None of those is a read grant, yet the
     * write response used to be the full record, so `PATCH {}` read any record the caller
     * may write. The record handed in is the one the write produced, so the answer
     * reflects its resulting ACL.
     *
     * Each branch repeats the show route's own checks for that principal:
     *
     *   app user     canRead(): collection `read` gate, tenancy, Record::canPrincipalRead
     *   key          `records.read` capability (type and scopes, as Gate::before asks on
     *                GET), then canKeyRead(): public-key collection gate, tenancy, and no
     *                `read` grant on the record unless master
     *   dashboard    RecordPolicy::view: membership, `records.read`, Record::canUserRead
     *
     * Gate::before is not asked for keys: during a write it answers by the WRITE route's
     * capability, which is the very conflation this method exists to undo.
     */
    public function mayReadWrittenRecord(PrincipalDTO $principal, App $app, Collection $collection, Record $record): bool
    {
        if ($principal->isAppUser()) {
            return $this->canRead($principal, $app, $collection, $record);
        }

        if ($principal->isKey()) {
            $appKey = $principal->appKey;

            if ($appKey === null || (int) $appKey->app_id !== $app->id) {
                return false;
            }

            if (! app(AppKeyCapabilityRegistry::class)->allowsCapability($appKey, 'records.read')) {
                return false;
            }

            return $this->canKeyRead($principal, $app, $collection, $record);
        }

        if ($principal->isDashboardUser() && $principal->appId === $app->id) {
            $user = User::find($principal->dashboardUserId);

            return $user !== null && Gate::forUser($user)->allows('view', $record);
        }

        return false;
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
