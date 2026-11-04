<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Creates the configured object-storage bucket.
 *
 * An S3 service starts empty, and neither a GitHub Actions `services:` container nor a
 * staging stack can run a vendor bootstrap image for it any more -- MinIO's `mc` went
 * the same way as its server. So the bucket is created by the application itself,
 * through the very disk configuration everything else then uses, which also makes this
 * the first real proof that the credentials and endpoint work.
 *
 * Refused in production: creating a bucket is an infrastructure action, and a
 * production bucket is provisioned deliberately rather than by an application that
 * happened to start.
 */
class EnsureBucketCommand extends Command
{
    protected $signature = 'mozia:ensure-bucket
                            {--strict : Exit non-zero when bucket privacy cannot be verified}';

    protected $aliases = ['mozia:integration-bucket'];

    protected $description = 'Create the configured object-storage bucket (non-production environments only)';

    /**
     * Assert the bucket is not world-readable, and say so plainly when that cannot be
     * checked.
     *
     * The `mc` bootstrap this command replaced ran `mc anonymous set private`
     * explicitly. AWS and the S3-compatible servers Mozia is tested against all create
     * private buckets, so this is defence in depth -- but "it defaults to private" is an
     * assumption, and an unverified assumption about who can read customer files is not
     * one to carry silently.
     *
     * Two things are checked, because they are two different mechanisms:
     * GetBucketAcl sees ACL grants, and GetBucketPolicyStatus sees a bucket policy with
     * `"Principal": "*"`, which makes every object world-readable while the ACL still
     * shows only the owner. `mc anonymous` sets a *policy*, so an ACL check alone cannot
     * observe the very setting this replaced.
     *
     * Only "this endpoint does not implement the call" is UNVERIFIED. AccessDenied, bad
     * credentials and transport errors are failures: they are not evidence of privacy,
     * and reporting them as success is how a check comes to mean nothing. --strict
     * turns UNVERIFIED into a failure too, for a deployment that needs the assurance.
     *
     * Neither call sees a per-object `public-read` ACL. Mozia never sets one -- uploads
     * go through FileService -- but the guarantee here is about the bucket.
     */
    protected function verifyPrivate(\Aws\S3\S3Client $client, string $bucket): int
    {
        $unverified = [];

        try {
            $result = $client->getBucketAcl(['Bucket' => $bucket]);
            $grants = $result->get('Grants');

            if (! is_array($grants)) {
                // A 200 with no Grants element proves nothing; it is not an empty ACL.
                $grants = [];
                $unverified[] = 'GetBucketAcl returned no Grants element';
            }
        } catch (\Throwable $e) {
            if (! $this->isUnimplemented($e)) {
                $this->error("Bucket privacy could not be checked: GetBucketAcl failed ({$e->getMessage()}).");

                return self::FAILURE;
            }

            $grants = [];
            $unverified[] = 'this object store does not implement GetBucketAcl';
        }

        $public = [];

        foreach ($grants as $grant) {
            $uri = $grant['Grantee']['URI'] ?? null;

            // The two canonical "anyone" groups. A grant to either makes the bucket
            // readable without credentials, which is exactly what the file ACL exists to
            // prevent.
            if (in_array($uri, [
                'http://acs.amazonaws.com/groups/global/AllUsers',
                'http://acs.amazonaws.com/groups/global/AuthenticatedUsers',
            ], true)) {
                $public[] = $uri.' => '.($grant['Permission'] ?? '?');
            }
        }

        try {
            if ($client->getBucketPolicyStatus(['Bucket' => $bucket])->search('PolicyStatus.IsPublic') === true) {
                $public[] = 'bucket policy grants public access';
            }
        } catch (\Throwable $e) {
            if ($this->isNoSuchPolicy($e)) {
                // No policy at all is the clean case, not an unchecked one.
            } elseif ($this->isUnimplemented($e)) {
                $unverified[] = 'this object store does not implement GetBucketPolicyStatus';
            } else {
                $this->error("Bucket privacy could not be checked: GetBucketPolicyStatus failed ({$e->getMessage()}).");

                return self::FAILURE;
            }
        }

        if ($public !== []) {
            $this->error("Bucket '{$bucket}' is PUBLIC: ".implode(', ', $public));

            return self::FAILURE;
        }

        if ($unverified !== []) {
            $this->warn('Bucket privacy is UNVERIFIED: '.implode('; ', $unverified).'.');

            return $this->option('strict') ? self::FAILURE : self::SUCCESS;
        }

        $this->info("Bucket '{$bucket}' grants no public access.");

        return self::SUCCESS;
    }

    /**
     * Did the endpoint say it does not implement this call, as opposed to refusing it?
     *
     * The distinction is the whole point: "not implemented" is a gap in the object
     * store, "access denied" is a gap in the credentials, and only the first is an
     * honest UNVERIFIED.
     */
    protected function isUnimplemented(\Throwable $e): bool
    {
        $code = $e instanceof \Aws\Exception\AwsException ? (string) $e->getAwsErrorCode() : '';

        return in_array($code, ['NotImplemented', 'MethodNotAllowed', 'UnsupportedOperation'], true)
            || ($e instanceof \Aws\Exception\AwsException && $e->getStatusCode() === 501);
    }

    protected function isNoSuchPolicy(\Throwable $e): bool
    {
        return $e instanceof \Aws\Exception\AwsException
            && in_array((string) $e->getAwsErrorCode(), ['NoSuchBucketPolicy', 'NoSuchBucketPolicyStatus'], true);
    }

    public function handle(): int
    {
        // This command creates infrastructure. Production buckets are provisioned
        // deliberately, not by whatever happens to boot.
        if (app()->environment('production')) {
            $this->error('mozia:ensure-bucket does not run in production. Provision the bucket deliberately.');

            return self::FAILURE;
        }

        $bucket = (string) config('filesystems.disks.s3.bucket');

        if ($bucket === '') {
            $this->error('filesystems.disks.s3.bucket is not configured.');

            return self::FAILURE;
        }

        /** @var \Aws\S3\S3Client $client */
        $client = Storage::disk('s3')->getClient();

        if ($client->doesBucketExist($bucket)) {
            $this->info("Bucket '{$bucket}' already exists.");

            return $this->verifyPrivate($client, $bucket);
        }

        $client->createBucket(['Bucket' => $bucket]);
        $client->waitUntil('BucketExists', ['Bucket' => $bucket]);

        $this->info("Created bucket '{$bucket}'.");

        return $this->verifyPrivate($client, $bucket);
    }
}
