<?php

namespace Modules\Files\app\Http\Controllers;

use App\Http\Traits\ApiResponse;
use App\Models\User;
use App\Support\PrincipalDTO;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\Apps\app\Models\App;
use Modules\Files\app\Http\Requests\UploadFileRequest;
use Modules\Files\app\Models\File;
use Modules\Files\app\Services\FileAuthorizationService;
use Modules\Files\app\Services\FileService;
use Modules\Files\app\Transformers\FileResource;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FileController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected FileService $fileService,
        protected FileAuthorizationService $authorization,
    ) {}

    /**
     * List files for an app.
     *
     * GET /api/apps/{app}/files
     * Query: ?limit=20&skip=0 (offset supported for backward compat)
     */
    public function index(Request $request, App $app): JsonResponse
    {
        $principal = $this->principal($request);
        abort_unless($this->authorization->canList($principal, $app, $this->dashboardUser($request)), 403);

        $limit = (int) $request->query('limit', 20);
        $skip = (int) ($request->query('skip') ?? $request->query('offset', 0));

        $result = $principal->isAppUser()
            ? $this->fileService->listForAppUser($app, $principal->appUserId, $limit, $skip)
            : $this->fileService->listForApp($app, $limit, $skip);

        return $this->paginatedResponse(
            FileResource::collection($result['items']),
            $result['total'],
            $limit,
            $skip,
        );
    }

    /**
     * Upload a file.
     *
     * POST /api/apps/{app}/files
     */
    public function store(UploadFileRequest $request, App $app): JsonResponse
    {
        $principal = $this->principal($request);
        abort_unless($this->authorization->canUpload($principal, $app, $this->dashboardUser($request)), 403);

        $file = $this->fileService->upload(
            $app,
            $principal->appUserId,
            $request->file('file'),
            $request->validated('acl'),
        );

        return $this->createdResponse(new FileResource($file));
    }

    /**
     * Download a file.
     *
     * GET /api/apps/{app}/files/{file}
     */
    public function show(Request $request, App $app, File $file): StreamedResponse
    {
        $principal = $this->principal($request);
        abort_unless($this->authorization->canRead($principal, $app, $file, $this->dashboardUser($request)), 404);

        return $this->fileService->download($file);
    }

    /**
     * Delete a file.
     *
     * DELETE /api/apps/{app}/files/{file}
     */
    public function destroy(Request $request, App $app, File $file): JsonResponse
    {
        $principal = $this->principal($request);
        abort_unless($this->authorization->canDelete($principal, $app, $file, $this->dashboardUser($request)), 404);

        $this->fileService->delete($file);

        return $this->deletedResponse('File deleted successfully.');
    }

    protected function principal(Request $request): PrincipalDTO
    {
        $principal = $request->attributes->get('principal');
        abort_unless($principal instanceof PrincipalDTO, 401);

        return $principal;
    }

    protected function dashboardUser(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }
}
