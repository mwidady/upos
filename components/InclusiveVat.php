<?php

namespace app\components;

final class InclusiveVat
{
    public static function breakdown($gross)
    {
        $gross = round((float) $gross, 2);
        $net = round($gross / 1.18, 2);

        return [
            'net' => $net,
            'vat' => round($gross - $net, 2),
            'gross' => $gross,
        ];
    }
}
