<?php

namespace App\Services\Catalog;

use App\Services\Export\CharbookPdfDocument;
use RuntimeException;

class ClassicPdfBuilder
{
    private const MAX_PIECE_BYTES = 6000;

    private const MAX_PAGES = 3000;

    /**
     * @param  list<array{title:string, text:string}>  $sections
     * @param  array{title:string, subtitle:?string, author:string, translators:list<string>}  $meta
     */
    public function build(array $sections, array $meta, string $output): void
    {
        $title = $this->clean($meta['title']);
        $author = $this->clean($meta['author']);

        $pdf = new CharbookPdfDocument('P', 'mm', 'A5', true, 'UTF-8', false);
        $pdf->runningTitle = mb_strimwidth($title, 0, 80, '…');
        $pdf->markLine = 'Dominio público';
        $pdf->SetCreator('CharBook Library');
        $pdf->SetAuthor($author);
        $pdf->SetTitle($title);
        $pdf->SetSubject('Obra de dominio público');
        $pdf->setCompression(true);
        $pdf->setFontSubsetting(true);
        $pdf->SetMargins(16, 18, 16);
        $pdf->SetHeaderMargin(8);
        $pdf->SetFooterMargin(10);
        $pdf->SetAutoPageBreak(true, 18);

        $this->titlePage($pdf, $title, $meta['subtitle'] ? $this->clean($meta['subtitle']) : null, $author, $meta['translators']);

        foreach ($sections as $index => $section) {
            $heading = $this->clean($section['title']);
            $paragraphs = $this->paragraphs($section['text']);
            if ($paragraphs === []) {
                continue;
            }
            if ($heading !== '' && mb_strtolower($paragraphs[0]) === mb_strtolower($heading)) {
                array_shift($paragraphs);
            }

            $pdf->AddPage();
            if ($heading !== '') {
                $pdf->Bookmark(mb_strimwidth($heading, 0, 120, '…'), 0, 0);
                $pdf->SetTextColor(20, 20, 20);
                $pdf->SetFont('dejavuserif', 'B', 13);
                $pdf->MultiCell(0, 0, $heading, 0, 'C');
                $pdf->Ln(5);
            } else {
                $pdf->Bookmark('Parte '.($index + 1), 0, 0);
            }

            $pdf->SetTextColor(25, 25, 25);
            $pdf->SetFont('dejavuserif', '', 10.5);
            foreach ($paragraphs as $paragraph) {
                $verse = $this->looksLikeVerse($paragraph);
                foreach ($this->pieces($paragraph) as $piece) {
                    $pdf->MultiCell(0, 0, $piece, 0, $verse ? 'L' : 'J', false, 1, '', '', true, 0, false, true, 0, 'T', false);
                    if ($pdf->getNumPages() > self::MAX_PAGES) {
                        throw new RuntimeException('La obra es demasiado extensa para generar un PDF.');
                    }
                }
                $pdf->Ln(1.6);
            }
        }

        if ($pdf->getNumPages() < 2) {
            throw new RuntimeException('La obra no tiene texto suficiente para generar un PDF.');
        }

        $pdf->Output($output, 'F');
    }

    /** @param  list<string>  $translators */
    private function titlePage(CharbookPdfDocument $pdf, string $title, ?string $subtitle, string $author, array $translators): void
    {
        $pdf->AddPage();
        $pdf->SetY(46);
        $pdf->SetTextColor(20, 20, 20);
        $pdf->SetFont('dejavuserif', 'B', 20);
        $pdf->MultiCell(0, 0, $title, 0, 'C');
        if ($subtitle) {
            $pdf->Ln(3);
            $pdf->SetFont('dejavuserif', 'I', 11);
            $pdf->SetTextColor(70, 70, 70);
            $pdf->MultiCell(0, 0, $subtitle, 0, 'C');
        }
        $pdf->Ln(8);
        $pdf->SetFont('dejavuserif', '', 12);
        $pdf->SetTextColor(60, 60, 60);
        $pdf->MultiCell(0, 0, $author, 0, 'C');
        if ($translators !== []) {
            $pdf->Ln(3);
            $pdf->SetFont('dejavuserif', 'I', 9.5);
            $pdf->MultiCell(0, 0, 'Traducción de '.implode(' y ', array_map(fn ($t) => $this->clean($t), $translators)), 0, 'C');
        }

        $pdf->SetY(152);
        $pdf->SetFont('dejavusans', '', 8);
        $pdf->SetTextColor(110, 110, 110);
        $pdf->MultiCell(0, 0, 'Obra de dominio público', 0, 'C');
        $pdf->Ln(2);
        $pdf->MultiCell(0, 0, 'Edición digital de CharBook Library', 0, 'C');
    }

    private function looksLikeVerse(string $paragraph): bool
    {
        $lines = explode("\n", $paragraph);
        if (count($lines) < 3) {
            return false;
        }
        $short = array_filter($lines, fn (string $line) => mb_strlen(trim($line)) <= 70);

        return count($short) / count($lines) >= 0.8;
    }

    /** @return list<string> */
    private function paragraphs(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $this->clean($text, true));
        $blocks = preg_split('/\n\s*\n/u', trim($text)) ?: [];

        return array_values(array_filter(array_map(
            fn (string $b) => trim(preg_replace('/[ \t]+/u', ' ', $b) ?? $b),
            $blocks,
        ), fn (string $b) => $b !== ''));
    }

    /** @return list<string> */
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
