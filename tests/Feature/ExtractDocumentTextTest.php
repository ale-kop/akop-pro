<?php

namespace Tests\Feature;

use App\Actions\Media\ExtractDocumentText;
use App\Enums\InteractionType;
use App\Models\Customer;
use App\Models\Interaction;
use App\Models\Organization;
use App\Models\User;
use App\Support\Tenancy;
use Illuminate\Filesystem\Filesystem as LaravelFilesystem;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem as Flysystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Tests\Concerns\RefreshesTenantDatabase;
use Tests\TestCase;

/**
 * A document is parsed once as it lands and the text is kept on the media row,
 * so every later reader takes the stored text instead of re-parsing the file —
 * this covers that extraction, including the "the parser can't read this" case,
 * which must not fail the upload it happens during.
 *
 * The media hangs off an `Interaction` in `Interaction::ATTACHMENTS`, which is
 * the one collection this action is called for (`StoreWhatsAppAttachment`).
 */
class ExtractDocumentTextTest extends TestCase
{
    use RefreshesTenantDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('media');
    }

    public function test_it_extracts_text_from_a_txt_file(): void
    {
        $media = $this->uploadDocument(UploadedFile::fake()->createWithContent('notas.txt', 'Vendo de forma consultiva.'));

        app(ExtractDocumentText::class)->handle($media);

        $this->assertSame('Vendo de forma consultiva.', $media->fresh()->getCustomProperty('extracted_text'));
    }

    public function test_it_extracts_text_from_a_markdown_file(): void
    {
        $media = $this->uploadDocument(
            UploadedFile::fake()->createWithContent('cv.md', "# CV\n\nEspecialista em vendas B2B.")
        );

        app(ExtractDocumentText::class)->handle($media);

        $this->assertSame("# CV\n\nEspecialista em vendas B2B.", $media->fresh()->getCustomProperty('extracted_text'));
    }

    public function test_it_extracts_text_from_a_real_pdf(): void
    {
        $media = $this->uploadDocument(new UploadedFile(
            base_path('tests/Fixtures/sample.pdf'),
            'sample.pdf',
            'application/pdf',
            null,
            true,
        ));

        app(ExtractDocumentText::class)->handle($media);

        $this->assertStringContainsString('Perfil de vendas consultivo', $media->fresh()->getCustomProperty('extracted_text'));
    }

    public function test_it_extracts_text_from_a_real_docx(): void
    {
        $media = $this->uploadDocument(new UploadedFile(
            base_path('tests/Fixtures/sample.docx'),
            'sample.docx',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            null,
            true,
        ));

        app(ExtractDocumentText::class)->handle($media);

        $this->assertStringContainsString('Perfil de vendas consultivo', $media->fresh()->getCustomProperty('extracted_text'));
    }

    /**
     * Windows-1252/ISO-8859-1 is a common real-world encoding for older or
     * non-English-locale .txt/.md files. Storing raw bytes here used to throw
     * an uncaught JsonEncodingException (`custom_properties` is cast to
     * `array`, saved via `json_encode()`, which fails outright on invalid
     * UTF-8) — crashing the upload request over a handful of accented
     * characters.
     */
    public function test_a_non_utf8_text_file_is_converted_instead_of_crashing_the_save(): void
    {
        $original = 'Currículo com acentuação: café, ação, José.';
        $latin1 = mb_convert_encoding($original, 'ISO-8859-1', 'UTF-8');

        $media = $this->uploadDocument(UploadedFile::fake()->createWithContent('curriculo.txt', $latin1));

        app(ExtractDocumentText::class)->handle($media);

        $this->assertSame($original, $media->fresh()->getCustomProperty('extracted_text'));
    }

    public function test_a_corrupt_pdf_extracts_to_an_empty_string_without_throwing(): void
    {
        // UploadedFile::fake()->create() produces garbage bytes, not a real
        // PDF — exactly the "this parser can't read it" case the Action must
        // survive without blocking the upload.
        $media = $this->uploadDocument(UploadedFile::fake()->create('curriculo.pdf', 20, 'application/pdf'));

        app(ExtractDocumentText::class)->handle($media);

        $this->assertSame('', $media->fresh()->getCustomProperty('extracted_text'));
    }

    /**
     * `Media::getPath()` only resolves to a real
     * filesystem path for a local disk — for a remote one (production's
     * `s3`) it still returns a string (the disk's `root`
     * config plus the relative path), just not one anything can open.
     * `file_get_contents()`/`PdfParser::parseFile()` on that string is
     * exactly the "Failed to open stream" the job hit.
     *
     * A plain `Storage::fake()` can't reproduce this: it always swaps in a
     * local driver, so `getPath()` stays correct regardless of the disk
     * name being faked. Instead this registers a driver whose Flysystem
     * adapter really reads/writes a temp directory while the `root` handed
     * to Laravel's path prefixer is a different, non-existent string — the
     * same divergence an S3 disk has by construction.
     */
    public function test_it_extracts_a_pdf_stored_on_a_disk_where_get_path_is_not_a_real_path(): void
    {
        $realRoot = storage_path('framework/testing/fake-remote-'.uniqid());
        (new LaravelFilesystem)->ensureDirectoryExists($realRoot);

        Storage::extend('fake-remote', function () use ($realRoot) {
            $adapter = new LocalFilesystemAdapter($realRoot);

            // The mismatch that matters: real reads/writes go through
            // $adapter (rooted at $realRoot), but the config handed to
            // FilesystemAdapter — and therefore getPath()'s path prefixer —
            // carries an unrelated root, the way an S3 disk's `root` never
            // corresponds to a local directory.
            return new FilesystemAdapter(new Flysystem($adapter), $adapter, ['root' => 'not-a-real-directory']);
        });

        config(['filesystems.disks.fake-remote' => ['driver' => 'fake-remote']]);

        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);
        Tenancy::useId($user->organization_id);

        $media = $user->addMedia(new UploadedFile(
            base_path('tests/Fixtures/sample.pdf'),
            'sample.pdf',
            'application/pdf',
            null,
            true,
        ))->preservingOriginal()->toMediaCollection(Interaction::ATTACHMENTS, 'fake-remote');

        $this->assertStringStartsWith('not-a-real-directory', $media->getPath());
        $this->assertFileDoesNotExist($media->getPath());

        app(ExtractDocumentText::class)->handle($media);

        $this->assertStringContainsString('Perfil de vendas consultivo', $media->fresh()->getCustomProperty('extracted_text'));
    }

    private function uploadDocument(UploadedFile $file): Media
    {
        // Without preservingOriginal(), MediaLibrary's default
        // `unlink($pathToFile)` after processing would delete the *source*
        // file — fine for a real, transient upload, but two of these point
        // straight at the committed fixtures under tests/Fixtures/, which must
        // survive the test run.
        return $this->interaction()->addMedia($file)
            ->preservingOriginal()
            ->toMediaCollection(Interaction::ATTACHMENTS);
    }

    private function interaction(): Interaction
    {
        $user = User::factory()->create(['organization_id' => Organization::factory()->create()]);

        Tenancy::useId($user->organization_id);

        $customer = Customer::create(['name' => 'Cliente', 'created_by' => $user->id]);

        return Interaction::create([
            'customer_id' => $customer->id,
            'user_id' => $user->id,
            'type' => InteractionType::WhatsApp,
            'content' => '[documento]',
            'occurred_at' => now(),
        ]);
    }
}
