<?php

namespace Glpi\Application\View;

use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

require __DIR__ . '/../vendor/autoload.php';

final class TemplateRenderer
{
    public static function getInstance(): self
    {
        return new self();
    }

    public function render(string $template, array $variables): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../provconnect/templates', 'provconnect');
        $twig = new Environment($loader, ['autoescape' => 'html', 'strict_variables' => true]);
        $twig->addFunction(new TwigFunction('__', static fn($message, $domain) => $message));
        return $twig->render($template, $variables);
    }
}
