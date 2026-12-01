composer config platform.ext-swoole 6.0.0
php -r '$f=$argv[1]."/composer.json"; $j=json_decode(file_get_contents($f),true); unset($j["require"]["ext-swoole"]); file_put_contents($f,json_encode($j,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES)."\n");' "$PACKAGE_SOURCE"
