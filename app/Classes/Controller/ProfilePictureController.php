<?php
declare(strict_types=1);

namespace App\Controller;

use App\Model\User;
use App\Repository\UserRepository;
use App\Service\ImageResizer;
use Hengeb\Router\Attribute\AllowIf;
use Hengeb\Router\Attribute\PublicAccess;
use Hengeb\Router\Attribute\QueryValue;
use Hengeb\Router\Attribute\RequestValue;
use Hengeb\Router\Attribute\Route;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

class ProfilePictureController extends Controller {
    // Maximale Größe von Profilbildern
    const profilbildMaxWidth = 800;
    const profilbildMaxHeight = 800;
    const thumbnailMaxWidth = 200;
    const thumbnailMaxHeight = 200;

    #[Route('GET /user/{username=>user}/profile-picture'), PublicAccess]
    public function show(User $user, #[QueryValue] string $size = 'full'): Response {
        if (!$this->currentUser->isLoggedIn()
            // Ausnhame: Profilbilder einiger Funktionsträger*innen sind öffentlich sichtbar
            && !$user->isMemberOfGroup('aufnahme') && !$user->isMemberOfGroup('vorstand')) {
            return $this->showError('Profilbilder sind nur für eingeloggte Mitglieder sichtbar.', 403);
        }

        if (!$user->get('profilbild') || !is_file($user->profilePicturePath)) {
            return $this->redirect('/img/profilbild-default.png');
        }

        // "jpeg" or "png"
        $type = strtolower(pathinfo($user->get('profilbild'), PATHINFO_EXTENSION));

        $prefix = $size === 'thumbnail' ? 'thumbnail-' : '';

        return new Response(
            file_get_contents(User::PROFILE_PICUTRE_DIRECTORY . '/' . $prefix . $user->get('profilbild')),
            headers: [
                'Content-Type' => 'image/' . $type,
                'Cache-Control' => 'max-age=3600, private',
            ]
        );
    }

    #[
        Route('POST /user/{username=>user}/profile-picture'),
        AllowIf(role: 'mvedit'),
        AllowIf(id: '$user->get("id")'),
    ]
    public function update(User $user, UserRepository $userRepository, ?UploadedFile $profilbild = null, #[RequestValue] bool $bildLoeschen = false): Response
    {
        if ($bildLoeschen) {
            $userRepository->saveProfilePicture($user, '');
            $user->deleteProfilePicture();
            return $this->isJsonResponse ? $this->json(["src" => ""]) : $this->redirect('/user/' . $user->get('username') . '/edit');
        }

        $file = $profilbild;

        if (!$file || $file->getError() === UPLOAD_ERR_NO_FILE || !$file->isValid()) {
            throw new \RuntimeException('Das Profilbild konnte nicht hochgeladen werden.');
        }

        $type = null;
        switch ($file->getMimeType()) {
            case 'image/jpeg':
                $type = 'jpeg';
                break;
            case 'image/png':
                $type = 'png';
                break;
            default:
                if ($this->isJsonResponse) {
                    throw new \RuntimeException('Das Profilbild konnte nicht hochgeladen werden. Unbekanntes Format.');
                } else {
                    // TODO: über den Redirect merken
                    $this->setTemplateVariable('profilbild_format_unbekannt', true);
                    return $this->redirect('/user/' . $user->get('username') . '/edit');
                }
        }

        $fileName = sprintf("%s-%s.%s", $user->get('id'), $user->get('username'), $type);
        $directory = User::PROFILE_PICUTRE_DIRECTORY;

        // Bei gleichem Format werden dieselben Pfade verwendet. Beide Dateien bis zum Speichern sichern.
        $backups = [];
        try {
            foreach ([
                $directory . '/' . $fileName => [self::profilbildMaxWidth, self::profilbildMaxHeight],
                $directory . '/thumbnail-' . $fileName => [self::thumbnailMaxWidth, self::thumbnailMaxHeight],
            ] as $path => $size) {
                $temp = tempnam($directory, 'upload-');
                if (!$temp || realpath(dirname($temp)) !== realpath($directory)) {
                    throw new \RuntimeException('Temporäre Datei konnte nicht erstellt werden.');
                }
                ImageResizer::resize($file->getPathname(), $temp, $type, $type, ...$size);

                $backup = is_file($path) ? $temp . '.old' : null;
                if ($backup && !rename($path, $backup)) {
                    throw new \RuntimeException('Das alte Profilbild konnte nicht gesichert werden.');
                }
                $backups[$path] = $backup;
                if (!rename($temp, $path)) {
                    throw new \RuntimeException('Das Profilbild konnte nicht gespeichert werden.');
                }
            }
            $userRepository->saveProfilePicture($user, $fileName);
        } catch (\Throwable $e) {
            foreach ($backups as $path => $backup) {
                if ($backup) {
                    rename($backup, $path);
                } elseif (is_file($path)) {
                    unlink($path);
                }
            }
            if (!empty($temp) && is_file($temp)) {
                unlink($temp);
            }
            throw $e;
        }

        foreach (array_filter($backups) as $backup) {
            unlink($backup);
        }
        // bei gleichem Dateinamen ist das alte Bild schon überschrieben, Löschen würde das neue entfernen
        if ($user->get('profilbild') !== $fileName) {
            $user->deleteProfilePicture();
        }
        $user->set('profilbild', $fileName);

        return $this->isJsonResponse ? $this->json(["src" => $user->profilePictureUrl]) : $this->redirect('/user/' . $user->get('username') . '/edit');
    }
}
