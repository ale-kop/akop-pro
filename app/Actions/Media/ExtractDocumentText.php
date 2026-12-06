<?php

namespace App\Actions\Media;

use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\Element\AbstractElement;
use PhpOffice\PhpWord\IOFactory;
use Smalot\PdfParser\Parser as PdfParser;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Converts an uploaded document into plain text once, at storage time, so
 * every later reader takes the stored text instead of re-parsing the file.
 *
 * `StoreWhatsAppAttachment` is the caller: a document a customer sends over
 * WhatsApp is parsed as it lands, and the text goes on the media row's
 * `custom_properties`.
 *
 * A file the parser cannot read (corrupt upload, malformed PDF) must not
 * block the upload itself — it just contributes no text, and the failure is
 * reported for later investigation.
 */
class ExtractDocumentText
{
    public function handle(Media $media): void
    {
        $text = $this->sanitizeEncoding($this->extract($media));

        $media->setCustomProperty('extracted_text', $text)->save();
    }

    /**
     * `custom_properties` is cast to `array`, so saving it goes through
     * `json_encode()` — which fails outright on invalid UTF-8. The `.txt`/
     * `.md` branch below reads raw bytes with no encoding normalization, and
     * plenty of real-world documents are Windows-1252/ISO-8859-1 (older or
     * non-English-locale files), so this is not an edge case: an unhandled
     * `JsonEncodingException` here previously took down the whole upload
     * request over a handful of accented characters.
     */
    private function sanitizeEncoding(string $text): string
    {
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $detected = mb_detect_encoding($text, ['Windows-1252', 'ISO-8859-1'], true);

        if ($detected) {
            $converted = @mb_convert_encoding($text, 'UTF-8', $detected);

            if ($converted !== false && mb_check_encoding($converted, 'UTF-8')) {
                return $converted;
            }
        }

        // Last resort: replace whatever still isn't valid UTF-8 rather than
        // let json_encode() crash the save over a handful of bad bytes.
        return mb_scrub($text, 'UTF-8');
    }

    private function extract(Media $media): string
    {
        try {
            return match (strtolower($media->extension)) {
                'pdf' => $this->fromPdf($media),
                'doc', 'docx' => $this->fromWord($media),
                default => $this->contents($media) ?: '',
            };
        } catch (Throwable $e) {
            report($e);

            return '';
        }
    }

    private function fromPdf(Media $media): string
    {
        return (new PdfParser)->parseContent($this->contents($media))->getText();
    }

    /**
     * PhpWord's readers open the path directly (ZipArchive for docx), so
     * there is no from-string equivalent to `Parser::parseContent()` — the
     * bytes have to land on the local filesystem regardless of which disk
     * the media actually lives on.
     */
    private function fromWord(Media $media): string
    {
        $readerName = strtolower($media->extension) === 'doc' ? 'MsDoc' : 'Word2007';

        $tempPath = tempnam(sys_get_temp_dir(), 'akop-doc-');
        file_put_contents($tempPath, $this->contents($media));

        try {
            $phpWord = IOFactory::load($tempPath, $readerName);
        } finally {
            unlink($tempPath);
        }

        $text = [];

        foreach ($phpWord->getSections() as $section) {
            foreach ($section->getElements() as $element) {
                if ($element instanceof AbstractElement && method_exists($element, 'getText')) {
                    $text[] = (string) $element->getText();
                }
            }
        }

        return implode("\n", array_filter($text));
    }

    /**
     * `Media::getPath()` only resolves to a real filesystem path when the
     * underlying disk is local — for a remote disk (e.g. S3) it still
     * returns a string (root + relative path), just not one anything can
     * open. Reading through `Storage::disk()` works for either.
     */
    private function contents(Media $media): string
    {
        return Storage::disk($media->disk)->get($media->getPathRelativeToRoot()) ?? '';
    }
}
