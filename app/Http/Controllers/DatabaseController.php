<?php

namespace App\Http\Controllers;

use App\Services\CookTransfer;
use App\Services\DatabaseTransfer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class DatabaseController extends Controller
{
    public function index()
    {
        return view('database', [
            'cooks' => DB::table('cooks')->whereNotNull('ended_at')->latest('ended_at')->get(['id', 'title', 'ended_at']),
        ]);
    }

    public function transfer(Request $request, DatabaseTransfer $database, CookTransfer $cooks)
    {
        $request->validate([
            'current_password' => 'required|string|current_password',
            'operation' => 'required|string|in:export,restore,export-cook,import-cook',
            'cook_id' => 'required_if:operation,export-cook|integer',
            'backup' => 'required_if:operation,restore,import-cook|file|max:'.($request->operation === 'restore' ? 131072 : 8192),
            'replace' => 'accepted_if:operation,restore',
        ]);

        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            if ($request->operation === 'export') {
                $file = $database->snapshot();

                return response()->download($file, basename($file), $headers)->deleteFileAfterSend();
            }
            if ($request->operation === 'export-cook') {
                $id = $request->integer('cook_id');
                $data = $cooks->export($id);

                return response()->streamDownload(fn () => print json_encode($data, JSON_THROW_ON_ERROR), "cook-$id.json", $headers);
            }

            if ($request->operation === 'import-cook') {
                $id = $cooks->import($request->file('backup')->get(), $request->user()->id);

                return back()->with('status', "Imported cook #$id.");
            }
            $database->restore($request->file('backup')->getRealPath());
        } catch (\DomainException $error) {
            return back()->withErrors(['backup' => $error->getMessage()]);
        } catch (HttpExceptionInterface|ValidationException $error) {
            throw $error;
        } catch (\Exception $error) {
            return back()->withErrors(['backup' => 'Import failed. Check the file format, database version and available disk space.']);
        }

        Auth::logoutCurrentDevice();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
