<?php

/*
 * This file is part of the Fraym package.
 *
 * (c) Alex Garshin <alxgarshin@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Fraym\Helper;

use Fraym\Enum\OperandEnum;
use Fraym\Interface\Helper;

/** Access rules for uploaded files. Settings come from UPLOADS[N] in .env, see docs/security.md */
abstract class UploadHelper implements Helper
{
    /** Identifies a not logged in uploader (e.g. a registration form) */
    public const GUEST_COOKIE = 'uploadGuest';

    /** A file name consists of two parts of this length: a random one and the uploader's signature */
    private const NAME_PART_LENGTH = 16;

    /** Get upload settings by directory name */
    public static function getUploadData(string $directory): ?array
    {
        foreach ($_ENV['UPLOADS'] ?? [] as $uploadData) {
            if ($uploadData['path'] === $directory . '/') {
                return $uploadData;
            }
        }

        return null;
    }

    /** Get the real path of a file lying directly in an upload directory. Anything outside of it = null */
    public static function getFilePath(string $directory, string $fileName): ?string
    {
        $directoryPath = INNER_PATH . 'public' . $_ENV['UPLOADS_PATH'] . $directory;
        $filePath = $directoryPath . '/' . $fileName;

        if (
            in_array($directory, ['', '.', '..'], true)
            || str_contains($fileName, '/')
            || preg_match('#\.php$#i', $fileName)
            || !is_file($filePath)
        ) {
            return null;
        }

        $realFilePath = realpath($filePath);

        return $realFilePath !== false && dirname($realFilePath) === realpath($directoryPath) ? $realFilePath : null;
    }

    /** Find a record the file is attached to */
    public static function findFileRecord(array $uploadData, string $fileName, ?array $order = null): ?array
    {
        foreach ((array) ($uploadData['tablename'] ?? []) as $tableName) {
            $record = DB->select(
                $tableName,
                [
                    [$uploadData['columnname'], '%' . $fileName . '%', [OperandEnum::LIKE]],
                ],
                true,
                $order,
            );

            if ($record) {
                return $record;
            }
        }

        return null;
    }

    /** Check the right to view a file. Uploads are public unless the type has viewrights: then the user must have
     *  the given right to the object the file record points to. The earliest record is used, so attaching
     *  someone else's file to a record of your own gives no access to it. */
    public static function checkViewAccess(?array $uploadData, string $fileName): bool
    {
        $viewRights = $uploadData['viewrights'] ?? null;

        if (is_null($viewRights)) {
            return true;
        }

        if (!CURRENT_USER->isLogged()) {
            return false;
        }

        $record = self::findFileRecord($uploadData, $fileName, ['created_at ASC', 'id ASC']);

        return !is_null($record)
            && RightsHelper::checkRights($viewRights['type'], $viewRights['obj_type'], $record[$viewRights['obj_id_column']]) === true;
    }

    /** Check the right to upload files of this type, including the CSRF token */
    public static function checkUploadAccess(array $uploadData): bool
    {
        if (!CURRENT_USER->isLogged()) {
            return $uploadData['guestupload'] ?? false;
        }

        if (
            CURRENT_USER->isBanned()
            || (!CURRENT_USER->isAuthenticatedViaBearer() && !AuthHelper::validateCsrfToken($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))
        ) {
            return false;
        }

        $uploadRights = $uploadData['uploadrights'] ?? [];

        return $uploadRights === [] || CURRENT_USER->isAdmin() || DataHelper::inArrayAny($uploadRights, CURRENT_USER->getAllRights());
    }

    /** Check the right to delete a file: only its uploader can, and only until it is attached to a record */
    public static function checkDeleteAccess(array $uploadData, mixed $fileName): bool
    {
        return is_string($fileName)
            && !is_null(self::getFilePath(rtrim($uploadData['path'], '/'), $fileName))
            && self::isUploadedByCurrentUser($fileName)
            && is_null(self::findFileRecord($uploadData, $fileName));
    }

    /** Generate an unpredictable file name that allows to recognize its uploader */
    public static function generateFileName(string $extension): string
    {
        if (!CURRENT_USER->isLogged() && is_null(CookieHelper::getCookie(self::GUEST_COOKIE))) {
            CookieHelper::batchSetCookie([self::GUEST_COOKIE => DataHelper::getRandomStringBin2hex(64)]);
        }

        $randomPart = DataHelper::getRandomStringBin2hex(self::NAME_PART_LENGTH);

        return $randomPart . self::getUploaderSignature($randomPart) . '.' . mb_strtolower($extension);
    }

    /** Check whether the file was uploaded by the current user (or by the same guest) */
    public static function isUploadedByCurrentUser(string $fileName): bool
    {
        $name = pathinfo($fileName, PATHINFO_FILENAME);

        return hash_equals(
            self::getUploaderSignature(substr($name, 0, self::NAME_PART_LENGTH)),
            substr($name, self::NAME_PART_LENGTH),
        );
    }

    private static function getUploaderSignature(string $randomPart): string
    {
        $guestToken = CookieHelper::getCookie(self::GUEST_COOKIE);
        $uploader = CURRENT_USER->isLogged() ? 'user:' . CURRENT_USER->id() : 'guest:' . (is_string($guestToken) ? $guestToken : '');

        return substr(
            hash_hmac('sha256', 'upload:' . $uploader . ':' . $randomPart, $_ENV['PROJECT_HASH_WORD']),
            0,
            self::NAME_PART_LENGTH,
        );
    }
}
