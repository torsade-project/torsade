<?php

// torsade/app/Enums/CableFamily.php

namespace App\Enums;

/**
 * What a cable is made of: what a connector takes, and what a medium is,
 * are compared by it.
 */
enum CableFamily: string
{
    case Copper = 'copper';
    case Fibre = 'fibre';
}
