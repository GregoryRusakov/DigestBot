<?php

declare(strict_types=1);

use DigestBot\Http\Handler\NotFoundHandler;
use Psr\Log\LoggerInterface;
use Slim\App;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\Twig;

return static function (App $app, Twig $twig, LoggerInterface $logger): void {
    $errors = $app->addErrorMiddleware(false, true, true, $logger);
    $errors->setErrorHandler(HttpNotFoundException::class, new NotFoundHandler($twig, $app->getResponseFactory()));
};
