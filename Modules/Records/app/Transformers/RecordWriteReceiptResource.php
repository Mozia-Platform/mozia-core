<?php

namespace Modules\Records\app\Transformers;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What a successful create or update returns to a principal that may write the record
 * but may not read the result (A3).
 *
 * Write permission is not read permission. A writer key, an app user named only in
 * `acl.write`, or a member whose role can update but not read was answered with the full
 * RecordResource -- every field, the ACL and the owner id -- so `PATCH {}` was a read of
 * any record the caller could write. That caller now gets confirmation that the write
 * landed and nothing a `GET` of the same record would refuse it.
 *
 * Kept: the record's identity (the caller named it on update and needs it on create) and
 * its timestamps, which every SDK's record decoder requires. Withheld: `data`, `included`,
 * `acl`, `created_by` and `is_owner`. `readable: false` tells a client the body was
 * withheld rather than empty; a readable record's body is RecordResource, unchanged, and
 * never carries the flag.
 *
 * @mixin \Modules\Records\app\Models\Record
 */
class RecordWriteReceiptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'app_id' => $this->app_id,
            'collection_id' => $this->collection_id,
            'readable' => false,
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}
