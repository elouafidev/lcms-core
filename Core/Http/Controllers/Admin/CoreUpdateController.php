<?php

declare(strict_types=1);

namespace Core\Http\Controllers\Admin;

use Core\Auth\Models\User;
use Core\Http\Controllers\Controller;
use Core\Updater\Backup\DatabaseBackupService;
use Core\Updater\CoreZipUpdater;
use Core\Updater\Exceptions\InvalidUpdatePackageException;
use Core\Updater\Models\UpdateHistory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Throwable;

class CoreUpdateController extends Controller
{
    /**
     * Display current platform version, readiness checks, and update history.
     */
    public function index(CoreZipUpdater $updater, DatabaseBackupService $databaseBackup): View
    {
        $currentVersion = (string) config('cms.version', '2.1.0');
        $history = UpdateHistory::with('user')->orderBy('id', 'desc')->get();

        $checks = [
            'zip_extension' => extension_loaded('zip'),
            'storage_writable' => is_writable(storage_path()),
            'max_upload_size' => ini_get('upload_max_filesize') ?: '2M',
            'post_max_size' => ini_get('post_max_size') ?: '8M',
            'memory_limit' => ini_get('memory_limit') ?: '128M',
            'signing_keys' => $updater->hasTrustedKeys(),
            'database_backup_policy' => (string) config('cms.updates.database_backup', 'required'),
            'database_backup_issue' => $databaseBackup->unsupportedReason(),
        ];

        return view('core::admin.settings.update', [
            'currentVersion' => $currentVersion,
            'history' => $history,
            'checks' => $checks,
        ]);
    }

    /**
     * Handle upload and execution of a Core ZIP update package.
     */
    public function upload(Request $request, CoreZipUpdater $updater): RedirectResponse
    {
        $request->validate([
            'update_zip' => ['required', 'file', 'mimes:zip', 'max:51200'],
        ]);

        $uploadedFile = $request->file('update_zip');
        if (! ($uploadedFile instanceof UploadedFile) || ! $uploadedFile->isValid()) {
            return back()->with('error', 'Le fichier transmis est invalide ou corrompu.');
        }

        $tempPath = $uploadedFile->getRealPath();
        if ($tempPath === false) {
            return back()->with('error', 'Impossible de localiser le fichier temporaire sur le serveur.');
        }

        /** @var User|null $user */
        $user = Auth::user();

        try {
            $result = $updater->updateFromZip($tempPath, $user);

            return back()->with('success', "Mise à jour réussie ! LCMS Core a été mis à niveau de la version {$result['from_version']} vers la version {$result['to_version']}.");
        } catch (InvalidUpdatePackageException $e) {
            // Rejected before any change; already written to the audit log by the updater.
            return back()->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return back()->with('error', $e->getMessage());
        }
    }
}
