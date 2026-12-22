<?php

namespace App\Support\Billing;

use App\Models\Document;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * Renders a frozen document to PDF from its own snapshot and lines only.
 * External resource fetching is off: no http(s), no local paths outside an
 * empty folder, no PHP or JavaScript. The logo travels inline as data.
 */
final class DocumentPdf
{
    /** The HTML the PDF is drawn from. Everything in it comes from the frozen document. */
    public static function html(Document $document): string
    {
        if (! $document->isFrozen()) {
            throw new LogicException('Only a sent or issued document has a PDF.');
        }

        $party = $document->party_snapshot;

        return view('billing.pdf', [
            'document' => $document,
            'business' => $party['business'] ?? [],
            'customer' => $party['customer'] ?? [],
            'lines' => $document->lines()->get(),
            'logo' => self::logoDataUri($party['business']['logo_path'] ?? null),
        ])->render();
    }

    public static function render(Document $document): string
    {
        $dompdf = new Dompdf(self::options());
        $dompdf->setPaper('A4');
        $dompdf->loadHtml(self::html($document), 'UTF-8');
        $dompdf->addInfo('Title', $document->title());
        $dompdf->render();

        return (string) $dompdf->output();
    }

    public static function filename(Document $document): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $document->number ?? 'document-'.$document->getKey()).'.pdf';
    }

    public static function options(): Options
    {
        $fonts = storage_path('framework/dompdf');
        $jail = storage_path('framework/dompdf/empty');
        File::ensureDirectoryExists($jail);

        $options = new Options;
        $options->setIsRemoteEnabled(false);
        $options->setIsPhpEnabled(false);
        $options->setIsJavascriptEnabled(false);
        $options->setChroot([$jail]);
        $options->setFontDir($fonts);
        $options->setFontCache($fonts);
        $options->setTempDir($fonts);
        $options->setDefaultFont('DejaVu Sans');
        // Only inline data may be loaded (the logo); file and network schemes are refused.
        $options->setAllowedProtocols(['data://' => ['rules' => []]]);

        return $options;
    }

    private static function logoDataUri(?string $path): ?string
    {
        if (! $path || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $mime = str_ends_with($path, '.png') ? 'image/png' : 'image/jpeg';

        return 'data:'.$mime.';base64,'.base64_encode((string) Storage::disk('local')->get($path));
    }
}
