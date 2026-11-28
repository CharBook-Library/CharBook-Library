<?php

namespace App\Services\Export;

class CharbookPdfDocument extends \TCPDF
{
    public string $runningTitle = '';

    public string $markLine = '';

    public function Header(): void
    {
        if ($this->getPage() <= 1 || $this->runningTitle === '') {
            return;
        }

        $this->SetFont('dejavuserif', 'I', 7);
        $this->SetTextColor(140, 140, 140);
        $this->Cell(0, 5, $this->runningTitle, 0, 0, 'C');
    }

    public function Footer(): void
    {
        $this->SetY(-12);
        $this->SetFont('dejavusans', '', 6.5);
        $this->SetTextColor(150, 150, 150);
        $this->Cell(0, 5, 'CharBook Library · '.$this->markLine.' · '.$this->getAliasNumPage(), 0, 0, 'C');
    }
}
