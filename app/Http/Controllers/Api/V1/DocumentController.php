<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\DeleteDocumentAction;
use App\Actions\UploadDocumentAction;
use App\Actions\VerifyDocumentAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDocumentRequest;
use App\Http\Requests\VerifyDocumentRequest;
use App\Http\Resources\DocumentAccessLogResource;
use App\Http\Resources\DocumentResource;
use App\Models\Document;
use App\Models\Task;
use App\Models\User;
use App\Services\DocumentVaultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DocumentController extends Controller
{
    public function __construct(
        protected DocumentVaultService $vaultService,
        protected UploadDocumentAction $uploadDocumentAction,
        protected VerifyDocumentAction $verifyDocumentAction,
        protected DeleteDocumentAction $deleteDocumentAction,
    ) {}

    /**
     * GET /api/v1/documents
     * List documents scoped to the authenticated user's role.
     */
    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', Document::class);

        $user = $request->user();
        $query = Document::with('owner:id,name,role');

        if ($user->isCustomer()) {
            $query->where('user_id', $user->id);
        } elseif ($user->isAgent() || $user->isProfessional()) {
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhereHas('task', function ($tq) use ($user) {
                        $tq->where('agent_id', $user->id)
                            ->orWhereHas('assignments', fn ($aq) => $aq->where('agent_id', $user->id));
                    })
                    ->orWhereHas('accessGrants', function ($gq) use ($user) {
                        $gq->where('agent_id', $user->id)
                            ->where(fn ($eq) => $eq->whereNull('expires_at')->orWhere('expires_at', '>', now()));
                    });
            });
        } elseif ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('task_id')) {
            $query->where('task_id', $request->integer('task_id'));
        }

        if ($request->filled('document_type')) {
            $query->where('document_type', $request->string('document_type')->toString());
        }

        if ($request->has('is_verified')) {
            $query->where('is_verified', $request->boolean('is_verified'));
        }

        $documents = $query->latest()->paginate(15);

        return response()->json([
            'success' => true,
            'data'    => DocumentResource::collection($documents->items()),
            'meta'    => [
                'current_page' => $documents->currentPage(),
                'last_page'    => $documents->lastPage(),
                'per_page'     => $documents->perPage(),
                'total'        => $documents->total(),
            ],
        ]);
    }

    /**
     * POST /api/v1/documents
     * Upload a document securely into the private Document Vault.
     */
    public function store(StoreDocumentRequest $request): JsonResponse
    {
        $this->authorize('create', Document::class);

        $task = null;
        if ($request->filled('task_id')) {
            $task = Task::findOrFail($request->integer('task_id'));
            $this->authorize('view', $task);
        }

        $document = $this->uploadDocumentAction->execute(
            uploader:     $request->user(),
            file:         $request->file('file'),
            documentType: $request->validated('document_type'),
            task:         $task,
            expiryDate:   $request->validated('expiry_date'),
            request:      $request,
        );

        return response()->json([
            'success'  => true,
            'message'  => 'ডকুমেন্ট নিরাপদ ভল্টে আপলোড হয়েছে।',
            'document' => new DocumentResource($document),
        ], 201);
    }

    /**
     * GET /api/v1/documents/{document}
     * Retrieve document metadata and a temporary signed URL.
     */
    public function show(Request $request, Document $document): JsonResponse
    {
        $this->authorize('view', $document);

        $this->vaultService->logAccess($document, $request->user()->id, 'VIEWED', $request);
        $document->load('owner:id,name,role');

        return response()->json([
            'success' => true,
            'data'    => new DocumentResource($document),
        ]);
    }

    /**
     * GET /api/v1/documents/{document}/signed-url
     * Generate a short-lived temporary signed URL for viewing or downloading.
     */
    public function signedUrl(Request $request, Document $document): JsonResponse
    {
        $this->authorize('view', $document);

        $ttlMinutes = max(1, min(60, $request->integer('expires_in', 15)));
        $download = $request->boolean('download', false);

        $url = $this->vaultService->generateSignedUrl(
            document:   $document,
            viewer:     $request->user(),
            ttlMinutes: $ttlMinutes,
            download:   $download,
        );

        return response()->json([
            'success'    => true,
            'url'        => $url,
            'expires_at' => now()->addMinutes($ttlMinutes)->toIso8601String(),
        ]);
    }

    /**
     * GET /api/v1/documents/{document}/download
     * Authenticated direct download stream from private storage.
     */
    public function download(Request $request, Document $document): StreamedResponse
    {
        $this->authorize('view', $document);

        $this->vaultService->logAccess($document, $request->user()->id, 'DOWNLOADED', $request);

        return $this->vaultService->streamFile($document, true);
    }

    /**
     * GET /api/v1/documents/{document}/stream
     * Signed temporary URL endpoint (validated by 'signed' middleware).
     */
    public function stream(Request $request, Document $document): StreamedResponse
    {
        $viewerId = $request->integer('uid');
        $viewer = $viewerId ? User::find($viewerId) : null;

        if (!$viewer || !$viewer->can('view', $document)) {
            abort(403, 'এই ডকুমেন্টটি দেখার অনুমতি নেই।');
        }

        $download = $request->boolean('download', false);
        $this->vaultService->logAccess(
            $document,
            $viewer->id,
            $download ? 'DOWNLOADED' : 'VIEWED',
            $request
        );

        return $this->vaultService->streamFile($document, $download);
    }

    /**
     * POST /api/v1/documents/{document}/verify
     * Staff marks a document as verified or unverified.
     */
    public function verify(VerifyDocumentRequest $request, Document $document): JsonResponse
    {
        $this->authorize('verify', $document);

        $document = $this->verifyDocumentAction->execute(
            document:   $document,
            isVerified: $request->boolean('is_verified'),
            actor:      $request->user(),
            request:    $request,
        );

        return response()->json([
            'success'  => true,
            'message'  => $document->is_verified
                ? 'ডকুমেন্ট ভেরিফাই করা হয়েছে।'
                : 'ডকুমেন্ট ভেরিফিকেশন বাতিল করা হয়েছে।',
            'document' => new DocumentResource($document),
        ]);
    }

    /**
     * GET /api/v1/documents/{document}/logs
     * Audit trail of uploads, views, downloads, and verifications.
     */
    public function logs(Document $document): JsonResponse
    {
        $this->authorize('viewLogs', $document);

        $logs = $document->accessLogs()
            ->with('user:id,name,role')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data'    => DocumentAccessLogResource::collection($logs->items()),
            'meta'    => [
                'current_page' => $logs->currentPage(),
                'last_page'    => $logs->lastPage(),
                'per_page'     => $logs->perPage(),
                'total'        => $logs->total(),
            ],
        ]);
    }

    /**
     * DELETE /api/v1/documents/{document}
     * Remove document from private storage and database.
     */
    public function destroy(Document $document): JsonResponse
    {
        $this->authorize('delete', $document);

        $this->deleteDocumentAction->execute($document);

        return response()->json([
            'success' => true,
            'message' => 'ডকুমেন্টটি ভল্ট থেকে মুছে ফেলা হয়েছে।',
        ]);
    }
}
