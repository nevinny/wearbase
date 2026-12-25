<?php

namespace App\Service\Support;

function gethostbynamel(string $host): array
{
    return $host === 'atelier.example.' ? ['93.184.216.34'] : ['93.184.216.34', '10.0.0.1'];
}
