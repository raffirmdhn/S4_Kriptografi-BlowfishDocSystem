<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\BlowfishService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DocumentController extends Controller
{
    private BlowfishService $blowfish;

    public function __construct(BlowfishService $blowfish)
    {
        $this->blowfish = $blowfish;
        $this->middleware('auth');
    }

    /**
     * Display list of user's documents
     */
    public function index()
    {
        $documents = auth()->user()->documents()->latest()->get();
        return view('documents.index', compact('documents'));
    }

    /**
     * Store uploaded document (encrypted)
     */
    public function store(Request $request)
    {
        $request->validate([
            'file' => 'required|file|max:10240|mimes:pdf,doc,docx,xls,xlsx,txt,png,jpg,jpeg', // 10MB max
        ]);

        $file = $request->file('file');
        $content = file_get_contents($file->getRealPath());

        // Benchmark encryption time
        $startTime = hrtime(true);

        try {
            $encrypted = $this->blowfish->encrypt($content, auth()->id());
        } catch (\Exception $e) {
            return back()->with('error', 'Encryption failed: ' . $e->getMessage());
        }

        $encryptionTime = (hrtime(true) - $startTime) / 1e9; // Convert to seconds

        // Save to database with transaction
        DB::beginTransaction();
        try {
            Document::create([
                'user_id' => auth()->id(),
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'size' => $file->getSize(),
                'encrypted_data' => $encrypted['ciphertext'], // Store as base64 text
                'iv' => $encrypted['iv'],
            ]);

            DB::commit();

            $timeFormatted = number_format($encryptionTime, 4);
            return redirect()->route('documents.index')
                ->with('success', "Document encrypted successfully in {$timeFormatted} seconds");
        } catch (\Exception $e) {
            DB::rollBack();
            return back()->with('error', 'Upload failed: ' . $e->getMessage());
        }
    }

    /**
     * Download decrypted document
     */
    public function download(Document $document)
    {
        // Authorization check
        if ($document->user_id !== auth()->id()) {
            abort(403, 'Unauthorized access to document');
        }

        // Benchmark decryption time
        $startTime = hrtime(true);

        try {
            $decrypted = $this->blowfish->decrypt(
                $document->encrypted_data,
                $document->iv,
                auth()->id()
            );
        } catch (\Exception $e) {
            return back()->with('error', 'Decryption failed: ' . $e->getMessage());
        }

        $decryptionTime = (hrtime(true) - $startTime) / 1e9;

        return response($decrypted)
            ->header('Content-Type', $document->mime_type)
            ->header('Content-Disposition', 'attachment; filename="' . $document->original_name . '"')
            ->header('X-Decryption-Time', number_format($decryptionTime, 4));
    }

    /**
     * Delete document
     */
    public function destroy(Document $document)
    {
        if ($document->user_id !== auth()->id()) {
            abort(403);
        }

        $document->delete();

        return redirect()->route('documents.index')
            ->with('success', 'Document deleted successfully');
    }
}
