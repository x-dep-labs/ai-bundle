<?php

// Три маленьких JPEG для тестов прогона набора с фото: php tests/fixtures/images/make.php (нужен ext-gd).
declare(strict_types=1);

foreach (['one' => [200, 40, 40], 'two' => [40, 160, 40], 'three' => [40, 40, 200]] as $name => [$r, $g, $b]) {
    $image = imagecreatetruecolor(32, 24);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, $r, $g, $b));
    imagejpeg($image, __DIR__.'/'.$name.'.jpg', 80);
}
