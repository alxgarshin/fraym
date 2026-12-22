<?php

declare(strict_types=1);

namespace Fraym\Tests\Unit\Helper;

use Fraym\Container;
use Fraym\Element\Attribute;
use Fraym\Element\Item\File;
use Fraym\Helper\{AuthHelper, UploadHelper};
use Fraym\Vendor\UploadHandler\UploadHandler;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class UploadHelperTest extends TestCase
{
    private const UPLOAD_DATA = ['path' => 'users/', 'tablename' => 'user', 'columnname' => 'photo'];

    private string $uploadsPath;

    public function testFileInsideUploadDirectoryIsFound(): void
    {
        self::assertSame(realpath($this->uploadsPath . 'users/a.png'), UploadHelper::getFilePath('users', 'a.png'));
    }

    /** @dataProvider outsidePaths */
    public function testPathOutsideUploadDirectoryIsRejected(string $directory, string $fileName): void
    {
        self::assertNull(UploadHelper::getFilePath($directory, $fileName));
    }

    public static function outsidePaths(): array
    {
        return [
            'env' => ['users', '../../../.env.prod'],
            'env via existing directory' => ['users', 'thumbnail/../../../../.env.prod'],
            'neighbour directory' => ['users', '../news/b.png'],
            'parent as directory' => ['..', 'uploads/users/a.png'],
            'current as directory' => ['.', 'index.php'],
            'empty directory' => ['', 'index.php'],
            'symlink outside' => ['users', 'link.png'],
            'php' => ['users', 'a.php'],
            'null byte' => ['users', "a.png\0"],
            'directory instead of file' => ['users', 'thumbnail'],
            'empty name' => ['users', ''],
        ];
    }

    public function testUploadHandlerStripsPathFromStringFileName(): void
    {
        $_GET['photo'] = 'thumbnail/../../../../.env.prod';

        $handlerReflection = new ReflectionClass(UploadHandler::class);
        $handler = $handlerReflection->newInstanceWithoutConstructor();
        $handlerReflection->getProperty('options')->setValue($handler, ['param_name' => 'photo']);

        self::assertSame(['.env.prod'], $handlerReflection->getMethod('get_file_names_params')->invoke($handler));
    }

    public function testFileNameIsRecognizedOnlyByItsUploader(): void
    {
        $fileName = UploadHelper::generateFileName('PNG');

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $fileName);
        self::assertTrue(UploadHelper::isUploadedByCurrentUser($fileName));

        $this->login(6);
        self::assertFalse(UploadHelper::isUploadedByCurrentUser($fileName));

        $this->login(null);
        self::assertFalse(UploadHelper::isUploadedByCurrentUser($fileName));
    }

    public function testGuestIsRecognizedByCookie(): void
    {
        $this->login(null);
        $_COOKIE[UploadHelper::GUEST_COOKIE] = 'guest-one';
        $fileName = UploadHelper::generateFileName('png');
        self::assertTrue(UploadHelper::isUploadedByCurrentUser($fileName));

        $_COOKIE[UploadHelper::GUEST_COOKIE] = 'guest-two';
        self::assertFalse(UploadHelper::isUploadedByCurrentUser($fileName));
    }

    public function testDeleteIsAllowedToUploaderUntilFileIsAttached(): void
    {
        $fileName = UploadHelper::generateFileName('png');
        file_put_contents($this->uploadsPath . 'users/' . $fileName, 'image');

        self::assertTrue(UploadHelper::checkDeleteAccess(self::UPLOAD_DATA, $fileName));
        self::assertFalse(UploadHelper::checkDeleteAccess(self::UPLOAD_DATA, 'a.png'));
        self::assertFalse(UploadHelper::checkDeleteAccess(self::UPLOAD_DATA, '../users/' . $fileName));
        self::assertFalse(UploadHelper::checkDeleteAccess(self::UPLOAD_DATA, [$fileName]));
        self::assertFalse(UploadHelper::checkDeleteAccess(self::UPLOAD_DATA, null));

        $this->setRecords([['id' => 1, 'photo' => '{a.png:' . $fileName . '}']]);
        self::assertFalse(UploadHelper::checkDeleteAccess(self::UPLOAD_DATA, $fileName));
    }

    public function testUploadAccess(): void
    {
        self::assertFalse(UploadHelper::checkUploadAccess(self::UPLOAD_DATA), 'No CSRF token');

        $_SERVER['HTTP_X_CSRF_TOKEN'] = AuthHelper::generateCsrfToken();
        self::assertTrue(UploadHelper::checkUploadAccess(self::UPLOAD_DATA));
        self::assertFalse(UploadHelper::checkUploadAccess(self::UPLOAD_DATA + ['uploadrights' => ['news']]));

        CURRENT_USER->setAllRights(['news']);
        self::assertTrue(UploadHelper::checkUploadAccess(self::UPLOAD_DATA + ['uploadrights' => ['news']]));

        CURRENT_USER->setAllRights(['admin']);
        self::assertTrue(UploadHelper::checkUploadAccess(self::UPLOAD_DATA + ['uploadrights' => ['news']]));

        CURRENT_USER->setAllRights(['banned']);
        self::assertFalse(UploadHelper::checkUploadAccess(self::UPLOAD_DATA));

        $this->login(null);
        self::assertFalse(UploadHelper::checkUploadAccess(self::UPLOAD_DATA));
        self::assertTrue(UploadHelper::checkUploadAccess(self::UPLOAD_DATA + ['guestupload' => true]));
    }

    public function testViewIsPublicUnlessViewRightsAreSet(): void
    {
        $privateUploadData = self::UPLOAD_DATA + [
            'viewrights' => ['type' => '{member}', 'obj_type' => '{conversation}', 'obj_id_column' => 'conversation_id'],
        ];

        $this->login(null);
        self::assertTrue(UploadHelper::checkViewAccess(null, 'a.png'));
        self::assertTrue(UploadHelper::checkViewAccess(self::UPLOAD_DATA, 'a.png'));
        self::assertFalse(UploadHelper::checkViewAccess($privateUploadData, 'a.png'));

        $this->login(5);
        self::assertFalse(UploadHelper::checkViewAccess($privateUploadData, 'a.png'), 'Not attached to any record');
    }

    public function testFileOfAnotherRecordIsNotRemoved(): void
    {
        $element = (new File())->setAttribute(new Attribute\File(uploadNum: 1));

        $this->setRecords([['id' => 2, 'photo' => '{a.png:a.png}']]);
        $element->remove('a.png');
        self::assertFileExists($this->uploadsPath . 'users/a.png');

        $this->setRecords([]);
        $element->remove('a.png');
        self::assertFileDoesNotExist($this->uploadsPath . 'users/a.png');
    }

    protected function setUp(): void
    {
        $_ENV['UPLOADS_PATH'] = '/uploads/';
        $_ENV['UPLOADS'] = [1 => self::UPLOAD_DATA];

        $this->uploadsPath = INNER_PATH . 'public/uploads/';
        mkdir($this->uploadsPath . 'users/thumbnail', 0o755, true);
        mkdir($this->uploadsPath . 'news');
        file_put_contents(INNER_PATH . '.env.prod', 'secret');
        file_put_contents($this->uploadsPath . 'index.php', '');
        file_put_contents($this->uploadsPath . 'users/a.png', 'image');
        file_put_contents($this->uploadsPath . 'users/a.php', '');
        file_put_contents($this->uploadsPath . 'news/b.png', 'image');
        symlink(INNER_PATH . '.env.prod', $this->uploadsPath . 'users/link.png');

        $this->login(5);
        $this->setRecords([]);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg(INNER_PATH));
        clearstatcache(true);
        $this->login(5);
        unset($_COOKIE[UploadHelper::GUEST_COOKIE], $_SERVER['HTTP_X_CSRF_TOKEN'], $_GET['photo']);
    }

    private function login(?int $id): void
    {
        CURRENT_USER->setId($id);
        CURRENT_USER->setSid($id);
        CURRENT_USER->setAllRights([]);
    }

    private function setRecords(array $records): void
    {
        Container::bind('db', new class ($records) {
            public function __construct(private array $records)
            {
            }

            public function select(string $tableName, array $criteria, bool $oneResult = false): array|false
            {
                [[$columnName, $pattern]] = $criteria;

                foreach ($this->records as $record) {
                    if (str_contains($record[$columnName], trim($pattern, '%'))) {
                        return $record;
                    }
                }

                return false;
            }
        });
    }
}
