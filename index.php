<?php
header("Content-Security-Policy: default-src 'self'; frame-ancestors 'none'; object-src 'none'; base-uri 'none'; form-action 'self'");
header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');
readfile(__DIR__.'/public/index.html');
