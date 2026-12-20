<?php

namespace app\components;

class ItemBarcode
{
    public static function generate()
    {
        return 'LY' . strtoupper(bin2hex(random_bytes(8)));
    }

    public static function svg($code)
    {
        if (!is_string($code) || !preg_match('/^[ -~]{1,40}$/D', $code)) {
            throw new \InvalidArgumentException('Invalid Code 128 value.');
        }
        $data = (new \Mpdf\Barcode())->getBarcodeArray($code, 'C128B');
        $quiet = 10;
        $width = $data['maxw'] + 2 * $quiet;
        $x = $quiet;
        $bars = '';
        foreach ($data['bcode'] as $bar) {
            $w = (int) $bar['w'];
            if ($bar['t'] && $w > 0) {
                $bars .= '<rect x="' . $x . '" y="0" width="' . $w . '" height="45"/>';
            }
            $x += $w;
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' 45"'
            . ' preserveAspectRatio="xMidYMid meet" role="img" aria-label="Code 128 barcode">'
            . '<rect width="100%" height="100%" fill="white"/><g fill="black">' . $bars . '</g></svg>';
    }
}
