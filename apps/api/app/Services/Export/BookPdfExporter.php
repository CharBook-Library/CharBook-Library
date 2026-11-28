<?php

namespace App\Services\Export;

use App\Models\Book;
use App\Services\Downloads\DownloadMark;
use App\Services\Downloads\DownloadRejected;

class BookPdfExporter
{
    private const RESTRICTED_PERMISSIONS = ['modify', 'copy', 'annot-forms', 'fill-forms', 'assemble'];

    private const MAX_PIECE_BYTES = 6000;

    /**
     * @param  list<array{title: string, body: string}>  $sections
     */
    public function render(Book $book, array $sections, DownloadMark $mark, string $path): void
    {
        $book->loadMissing(['author', 'creator']);

        $title = $this->clean($book->title ?: 'Obra');
        $author = $this->clean($book->creator->name ?? $book->author->name ?? 'CharBook Library');

        $pdf = new CharbookPdfDocument('P', 'mm', 'A5', true, 'UTF-8', false);
        $pdf->runningTitle = mb_strimwidth($title, 0, 80, '…');
        $pdf->markLine = $mark->line();

        $pdf->SetCreator('CharBook Library');
        $pdf->SetAuthor($author);
        $pdf->SetTitle($title);
        $pdf->SetSubject($mark->line());
        $pdf->SetKeywords('CharBook Library, '.$mark->code);
        $pdf->setCompression((bool) config('downloads.pdf.compress', true));
        if (config('downloads.pdf.encrypt', true)) {
            $pdf->SetProtection(self::RESTRICTED_PERMISSIONS, '', bin2hex(random_bytes(16)), 2);
        }

        $pdf->setFontSubsetting(true);
        $pdf->SetMargins(16, 18, 16);
        $pdf->SetHeaderMargin(8);
        $pdf->SetFooterMargin(10);
        $pdf->SetAutoPageBreak(true, 18);

        $this->titlePage($pdf, $book, $title, $author, $mark);
        $maxPages = (int) config('downloads.max_pages');

        foreach ($sections as $index => $section) {
            $sectionTitle = $this->clean($section['title']) ?: 'Capítulo '.($index + 1);

            $pdf->AddPage();
            $pdf->Bookmark($sectionTitle, 0, 0);
            $pdf->SetTextColor(20, 20, 20);
            $pdf->SetFont('dejavuserif', 'B', 14);
            $pdf->MultiCell(0, 0, $sectionTitle, 0, 'C');
            $pdf->Ln(5);

            $pdf->SetFont('dejavuserif', '', 10.5);
            foreach ($this->paragraphs($section['body']) as $paragraph) {
                foreach ($this->pieces($paragraph) as $piece) {
                    $pdf->MultiCell(0, 0, $piece, 0, 'J', false, 1, '', '', true, 0, false, true, 0, 'T', false);

                    if ($pdf->getNumPages() > $maxPages) {
                        throw new DownloadRejected('too_long', 422, 'La obra es demasiado extensa para descargarse en un solo archivo.');
                    }
                }
                $pdf->Ln(1.6);
            }
        }

        $pdf->Output($path, 'F');
    }

    private function titlePage(CharbookPdfDocument $pdf, Book $book, string $title, string $author, DownloadMark $mark): void
    {
        $pdf->AddPage();
        $pdf->SetY(52);
        $pdf->SetTextColor(20, 20, 20);
        $pdf->SetFont('dejavuserif', 'B', 20);
        $pdf->MultiCell(0, 0, $title, 0, 'C');
        $pdf->Ln(6);
        $pdf->SetFont('dejavuserif', 'I', 12);
        $pdf->SetTextColor(80, 80, 80);
        $pdf->MultiCell(0, 0, $author, 0, 'C');

        $pdf->SetY(150);
        $pdf->SetFont('dejavuserif', '', 9);
        $pdf->SetTextColor(110, 110, 110);
        $pdf->MultiCell(0, 0, 'Publicado en CharBook Library', 0, 'C');
        $pdf->Ln(4);
        $pdf->SetFont('dejavusans', '', 7.5);
        $pdf->MultiCell(0, 0, $this->rightsNotice($book, $author), 0, 'C');
        $pdf->Ln(2);
        $pdf->MultiCell(0, 0, $mark->line(), 0, 'C');
    }

    public function rightsNotice(Book $book, string $author): string
    {
        if ($book->is_original) {
            return "© {$author}. Todos los derechos reservados. Esta copia es para uso personal: no está permitido compartirla, venderla ni publicarla.";
        }

        return 'Copia descargada para lectura personal desde CharBook Library.';
    }

    /**
     * @return list<string>
     */
    private function paragraphs(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $this->clean($text, true));
        $blocks = preg_split('/\n{2,}/', trim($text)) ?: [];

        return array_values(array_filter(array_map('trim', $blocks), fn (string $b) => $b !== ''));
    }

    /**
     * @return list<string>
     */
    private function pieces(string $paragraph): array
    {
        $pieces = [];
        $offset = 0;
        $total = strlen($paragraph);

        while ($total - $offset > self::MAX_PIECE_BYTES) {
            $window = mb_strcut($paragraph, $offset, self::MAX_PIECE_BYTES, 'UTF-8');
            $cut = (int) strrpos($window, "\n");
            if ($cut < self::MAX_PIECE_BYTES / 2) {
                $cut = (int) strrpos($window, ' ');
            }
            if ($cut < self::MAX_PIECE_BYTES / 2) {
                $cut = strlen($window);
            }

            $pieces[] = trim(substr($window, 0, $cut));
            $offset += $cut;
        }
        $pieces[] = trim(substr($paragraph, $offset));

        return array_values(array_filter($pieces, fn (string $piece) => $piece !== ''));
    }

    private function clean(string $text, bool $multiline = false): string
    {
        $text = mb_scrub($text, 'UTF-8');
        $pattern = $multiline ? '/[^\P{C}\n\t]+/u' : '/\p{C}+/u';

        return trim((string) preg_replace($pattern, $multiline ? '' : ' ', $text));
    }
}
