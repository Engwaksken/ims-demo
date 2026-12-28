<?php
declare(strict_types=1);

/**
 * Load a report's HTML with room for the logo that ims_brand_pdf() draws afterwards, so the
 * logo sits above the title on every page. Use it instead of loadHtml() for a branded PDF.
 *
 * $top is the page's top margin in points; the logo ends 50pt from the top of the page.
 */
function ims_pdf_load(object $pdf, string $html, float $top = 60.0): void
{
    // The html rule covers reports whose own "* { margin: 0 }" would undo the page margin.
    $css = '<style>@page { margin-top: ' . $top . 'pt; } html { margin-top: ' . $top . 'pt !important; }</style>';
    $at = stripos($html, '</head>');
    $pdf->loadHtml($at === false ? $css . $html : substr_replace($html, $css, $at, 0), 'UTF-8');

    // Where the page text starts, and how its first line (the title) is aligned: the logo follows both.
    $place = new stdClass();
    $place->left = null;
    $place->centred = null;
    $GLOBALS['IMS_PDF_PLACE'] = [spl_object_id($pdf) => $place];
    $pdf->setCallbacks([['event' => 'begin_frame', 'f' => static function ($frame) use ($place): void {
        if ($place->centred !== null) {
            return;
        }
        $node = $frame->get_node();
        if ($node->nodeName === 'body' && $place->left === null) {
            $place->left = (float)$frame->get_content_box()['x'];
        } elseif ($node->nodeName === '#text' && trim((string)$node->nodeValue) !== '') {
            $place->centred = $frame->get_style()->text_align === 'center';
        }
    }]]);
}

/** Apply the organisation logo and a subtle logo watermark to a rendered Dompdf document. */
function ims_brand_pdf(object $pdf): void
{
    if (!method_exists($pdf, 'getCanvas')) {
        return;
    }

    // Prefer the uploaded site logo. JPEGs work even on servers without PHP GD.
    $publicRoot = dirname(__DIR__, 2) . '/public';
    $branding = $GLOBALS['IMS_SITE_BRANDING'] ?? [];
    $logo = $publicRoot . '/images/logo-pdf.jpg';
    $siteLogo = (string)($branding['logo'] ?? '');
    $logoQuery = [];
    parse_str((string)(parse_url($siteLogo, PHP_URL_QUERY) ?? ''), $logoQuery);
    $logoFile = (string)($logoQuery['file'] ?? '');
    if (preg_match('/\A[a-f0-9]{32}\.(png|jpe?g|webp)\z/i', $logoFile, $matches)) {
        $customLogo = $publicRoot . '/uploads/site-branding/' . $logoFile;
        $extension = strtolower($matches[1]);
        if (is_file($customLogo) && (in_array($extension, ['jpg','jpeg'], true) || extension_loaded('gd'))) {
            $logo = $customLogo;
        }
    }
    if (!is_file($logo)) {
        error_log('PDF branding skipped: public/images/logo-pdf.jpg was not found.');
        return;
    }
    $dimensions = @getimagesize($logo);
    $aspectRatio = is_array($dimensions) && !empty($dimensions[0]) && !empty($dimensions[1])
        ? (float)$dimensions[0] / (float)$dimensions[1]
        : 3.0;

    // After ims_pdf_load() the logo lines up with the title; otherwise it sits at the left.
    $place = $GLOBALS['IMS_PDF_PLACE'][spl_object_id($pdf)] ?? null;
    $logoLeft = $place !== null && $place->left !== null ? max(16.0, (float)$place->left) : 28.0;
    $logoCentred = $place !== null && $place->centred === true;

    $canvas = $pdf->getCanvas();
    $canvas->page_script(static function ($pageNumber, $pageCount, $canvas) use ($logo, $aspectRatio, $logoLeft, $logoCentred): void {
        $pageWidth = $canvas->get_width();
        $pageHeight = $canvas->get_height();
        $watermarkWidth = min(320.0, 170.0 * $aspectRatio);
        $watermarkHeight = $watermarkWidth / $aspectRatio;
        $headerWidth = min(120.0, 34.0 * $aspectRatio);
        $headerHeight = $headerWidth / $aspectRatio;

        try {
            // Keep the watermark light enough that report content remains readable.
            $canvas->set_opacity(0.075);
            $canvas->image($logo, ($pageWidth - $watermarkWidth) / 2, ($pageHeight - $watermarkHeight) / 2, $watermarkWidth, $watermarkHeight, 'normal');
            $canvas->set_opacity(1.0);

            // A compact header mark is repeated on every page.
            $canvas->image($logo, $logoCentred ? ($pageWidth - $headerWidth) / 2 : $logoLeft, 16, $headerWidth, $headerHeight, 'normal');
        } catch (\Throwable $error) {
            // An unavailable image extension must not make an otherwise valid report fail.
            error_log('PDF logo could not be embedded: ' . $error->getMessage());
        }
    });
}
