<?php

use App\Libraries\WebsiteImageValidator;
use App\Controllers\WebsiteManagementController;
use CodeIgniter\HTTP\Files\UploadedFile;
use CodeIgniter\HTTP\IncomingRequest;
use CodeIgniter\HTTP\Response;
use PHPUnit\Framework\TestCase;

final class WebsiteImageValidatorTest extends TestCase
{
    private array $fixtures = [];

    private function fixture(string $type): string
    {
        if (!isset($this->fixtures[$type])) {
            $images = json_decode(file_get_contents(ROOTPATH . 'tests/_support/Fixtures/website-images.json'), true);
            $path = tempnam(sys_get_temp_dir(), 'website-image-');
            file_put_contents($path, base64_decode($images[$type]));
            $this->fixtures[$type] = $path;
        }
        return $this->fixtures[$type];
    }

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $path) unlink($path);
        parent::tearDown();
    }

    private function upload(string $path, string $name): UploadedFile
    {
        $file = $this->getMockBuilder(UploadedFile::class)
            ->setConstructorArgs([$path, $name, 'image/png', filesize($path), UPLOAD_ERR_OK])
            ->onlyMethods(['isValid', 'move'])->getMock();
        $file->method('isValid')->willReturn(true);
        $file->expects($this->never())->method('move');
        return $file;
    }

    public function testAcceptsActualPngJpegAndWebpImages(): void
    {
        foreach ([
            ['png', 'logo.PNG'],
            ['jpg', 'photo.jpg'],
            ['jpg', 'photo.jpeg'],
            ['webp', 'background.webp'],
        ] as [$path, $name]) {
            $this->assertNull(WebsiteImageValidator::validate($this->upload($this->fixture($path), $name)));
        }
    }

    public function testRejectsDisallowedExtensionsAndMismatchedImageTypes(): void
    {
        foreach (['logo.gif', 'logo.svg', 'logo.php', 'logo.jpg', 'logo.webp'] as $name) {
            $this->assertNotNull(WebsiteImageValidator::validate($this->upload($this->fixture('png'), $name)));
        }
    }

    public function testRenamedTextFileIsNotAcceptedAsAnImage(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'website-image-');
        try {
            file_put_contents($path, '<?php echo "not an image";');
            $this->assertNotNull(WebsiteImageValidator::validate($this->upload($path, 'fake.png')));
        } finally {
            unlink($path);
        }
    }

    public function testEmptyInputsAreOptionalAndUploadErrorsAreRejected(): void
    {
        $this->assertNull(WebsiteImageValidator::validate(null));
        $empty = new UploadedFile('', '', null, 0, UPLOAD_ERR_NO_FILE);
        $this->assertNull(WebsiteImageValidator::validate($empty));
        $failed = new UploadedFile('', 'image.png', 'image/png', 0, UPLOAD_ERR_INI_SIZE);
        $this->assertNotNull(WebsiteImageValidator::validate($failed));
    }

    public function testEveryFileInputIsValidatedBeforeDatabaseAndFileChanges(): void
    {
        $labels = ['navbar_logo' => 'Logo Navbar', 'homepage_logo' => 'Logo Homepage', 'login_background_image' => 'Background Login'];
        foreach ($labels as $invalidField => $label) {
            $reflection = new ReflectionClass(WebsiteManagementController::class);
            $controller = $reflection->newInstanceWithoutConstructor();
            $valid = $this->upload($this->fixture('png'), 'logo.png');
            $invalid = $this->upload($this->fixture('png'), 'logo.gif');
            $request = $this->createMock(IncomingRequest::class);
            $request->method('isAJAX')->willReturn(true);
            $request->method('getPost')->with('site_name')->willReturn('Library');
            $request->method('getFile')->willReturnCallback(fn($field) => $field === $invalidField ? $invalid : $valid);
            $response = $this->createMock(Response::class);
            $response->expects($this->once())->method('setStatusCode')->with(422)->willReturnSelf();
            $response->expects($this->once())->method('setJSON')->with($this->callback(
                fn($body) => !$body['success'] && str_starts_with($body['message'], $label . ':')
            ))->willReturnSelf();
            $reflection->getProperty('request')->setValue($controller, $request);
            $reflection->getProperty('response')->setValue($controller, $response);
            $this->assertSame($response, $controller->update());
        }
    }
}
