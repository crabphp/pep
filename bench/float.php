<?php
function mandelbrot(int $size): int {
    $inside = 0;
    for ($row = 0; $row < $size; $row++) {
        $ci = 2.0 * $row / $size - 1;
        for ($column = 0; $column < $size; $column++) {
            $cr = 2.0 * $column / $size - 1.5;
            $zr = 0.0;
            $zi = 0.0;
            $left = 50;
            while ($left > 0 && $zr * $zr + $zi * $zi <= 4) {
                $next = $zr * $zr - $zi * $zi + $cr;
                $zi = 2 * $zr * $zi + $ci;
                $zr = $next;
                $left--;
            }
            if ($left === 0) { $inside++; }
        }
    }
    return $inside;
}

final class Body {
    public function __construct(public float $x, public float $y, public float $z, public float $vx, public float $vy, public float $vz, public float $mass) {}
}

/** @param list<Body> $bodies */
function energy(array $bodies): float {
    $sum = 0.0;
    foreach ($bodies as $i => $a) {
        $sum += 0.5 * $a->mass * ($a->vx * $a->vx + $a->vy * $a->vy + $a->vz * $a->vz);
        for ($j = $i + 1; $j < count($bodies); $j++) {
            $b = $bodies[$j];
            $dx = $a->x - $b->x;
            $dy = $a->y - $b->y;
            $dz = $a->z - $b->z;
            $sum -= $a->mass * $b->mass / sqrt($dx * $dx + $dy * $dy + $dz * $dz);
        }
    }
    return $sum;
}

function planets(int $steps): float {
    $bodies = [
        new Body(0, 0, 0, 0, 0, 0, 39.47841760435743),
        new Body(4.841431442464721, -1.1603200440274284, -0.10362204447112311, 0.606326392995832, 2.81198684491626, -0.02521836165988763, 0.03769367487038949),
        new Body(8.34336671824458, 4.124798564124305, -0.4035234171143214, -1.0107743461787924, 1.8256623712304119, 0.008415761376584154, 0.011286326131968767),
        new Body(12.894369562139131, -15.111151401698631, -0.22330757889265573, 1.0827910064415354, 0.8687130181696082, -0.010832637401363636, 0.0017237240570597112),
        new Body(15.379697114850917, -25.919314609987964, 0.17925877295037118, 0.979090732243898, 0.5946989986476762, -0.034755955504078104, 0.0020336868699246304),
    ];
    for ($step = 0; $step < $steps; $step++) {
        for ($i = 0; $i < 5; $i++) {
            for ($j = $i + 1; $j < 5; $j++) {
                $dx = $bodies[$i]->x - $bodies[$j]->x;
                $dy = $bodies[$i]->y - $bodies[$j]->y;
                $dz = $bodies[$i]->z - $bodies[$j]->z;
                $square = $dx * $dx + $dy * $dy + $dz * $dz;
                $pull = 0.01 / ($square * sqrt($square));
                $mine = $bodies[$i]->mass * $pull;
                $other = $bodies[$j]->mass * $pull;
                $bodies[$i]->vx -= $dx * $other;
                $bodies[$i]->vy -= $dy * $other;
                $bodies[$i]->vz -= $dz * $other;
                $bodies[$j]->vx += $dx * $mine;
                $bodies[$j]->vy += $dy * $mine;
                $bodies[$j]->vz += $dz * $mine;
            }
        }
        for ($i = 0; $i < 5; $i++) {
            $bodies[$i]->x += 0.01 * $bodies[$i]->vx;
            $bodies[$i]->y += 0.01 * $bodies[$i]->vy;
            $bodies[$i]->z += 0.01 * $bodies[$i]->vz;
        }
    }
    return energy($bodies);
}

echo mandelbrot(800), "\n";
echo json_encode(planets(100000)), "\n";
