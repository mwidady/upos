<?php

namespace app\components;

use Mpdf\Mpdf;

final class BarcodeSheet
{
    const ROWS_PER_PAGE = 10;
    const MARGIN = 3;

    private $pdf;
    private $width;
    private $height;
    private $gap;
    private $columns;
    private $count = 0;

    public function __construct($width, $height, $gap, $tempDir, $columns = 35)
    {
        $this->width = $width;
        $this->height = $height;
        $this->gap = $gap;
        $this->columns = $columns;
        $pageWidth = 2 * self::MARGIN + $columns * $width + ($columns - 1) * $gap;
        $pageHeight = 2 * self::MARGIN + self::ROWS_PER_PAGE * $height + (self::ROWS_PER_PAGE - 1) * $gap;
        $this->pdf = new Mpdf([
            'format' => [$pageWidth, $pageHeight], 'orientation' => 'P',
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0,
            'tempDir' => $tempDir,
        ]);
        $this->pdf->SetTitle('Item barcode sheets');
        $this->pdf->SetAutoPageBreak(false);
    }

    public function add($name, $code)
    {
        if (!is_string($code) || !preg_match('/^[ -~]{1,40}$/D', $code)) {
            return false;
        }
        $bars = (new \Mpdf\Barcode())->getBarcodeArray($code, 'C128B');
        if (!$bars || empty($bars['maxw'])) {
            return false;
        }

        $perPage = $this->columns * self::ROWS_PER_PAGE;
        $slot = $this->count % $perPage;
        if ($slot === 0) {
            $this->pdf->AddPage();
        }
        $col = $slot % $this->columns;
        $row = intdiv($slot, $this->columns);
        $x = self::MARGIN + $col * ($this->width + $this->gap);
        $y = self::MARGIN + $row * ($this->height + $this->gap);

        // Light outlines mark the cutting edges; leave quiet zones inside each label.
        $this->pdf->SetDrawColor(190, 190, 190);
        $this->pdf->SetLineWidth(0.15);
        $this->pdf->Rect($x, $y, $this->width, $this->height);
        $this->pdf->SetTextColor(0, 0, 0);
        $this->pdf->SetFont('dejavusans', 'B', 8);
        $this->pdf->SetXY($x + 1, $y + 1);
        $this->pdf->Cell($this->width - 2, 4, $this->fitText($name, $this->width - 2), 0, 0, 'C');

        $module = ($this->width - 2) / ($bars['maxw'] + 20);
        $barX = $x + 1 + 10 * $module;
        $barY = $y + 5.5;
        $barHeight = $this->height - 11;
        $this->pdf->SetFillColor(0, 0, 0);
        foreach ($bars['bcode'] as $bar) {
            $barWidth = $bar['w'] * $module;
            if ($bar['t'] && $barWidth > 0) {
                $this->pdf->Rect($barX, $barY, $barWidth, $barHeight, 'F');
            }
            $barX += $barWidth;
        }
        $this->pdf->SetFont('dejavusans', '', 7);
        $this->pdf->SetXY($x + 1, $y + $this->height - 4.5);
        $this->pdf->Cell($this->width - 2, 4, $this->fitText($code, $this->width - 2), 0, 0, 'C');
        $this->count++;
        return true;
    }

    private function fitText($text, $width)
    {
        $text = preg_replace('/[\r\n]+/', ' ', (string) $text);
        if ($this->pdf->GetStringWidth($text) <= $width) {
            return $text;
        }
        while ($text !== '' && $this->pdf->GetStringWidth($text . '...') > $width) {
            $text = mb_substr($text, 0, -1, 'UTF-8');
        }
        return $text . '...';
    }

    public function output()
    {
        return $this->pdf->Output('', 'S');
    }
}
