<?php

/**
 * Vercel serverless entrypoint: hands every request to Laravel's front
 * controller. Paths resolve correctly because __DIR__ inside
 * public/index.php refers to public/ regardless of the requiring file.
 */
require __DIR__.'/../public/index.php';
