<?php

declare(strict_types=1);

/**
 * Builds the public HTML documentation (GitHub Pages) from the Markdown pages of docs/.
 *
 *   composer run docs          (or: php docs/_build/build.php)
 *
 * The Markdown files are the single source of truth: never edit the generated *.html by hand.
 * Output is deterministic (LF line endings, no timestamps) so CI can check it is up to date.
 */

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\GithubFlavoredMarkdownExtension;
use League\CommonMark\MarkdownConverter;

$docsDir = dirname(__DIR__);
$rootDir = dirname($docsDir);

require $rootDir.'/vendor/autoload.php';

const REPOSITORY_URL = 'https://github.com/elouafidev/lcms-core';

/**
 * Navigation order: Markdown source => [output file, menu label].
 *
 * @var array<string, array{0: string, 1: string}> $pages
 */
$pages = [
    'README.md' => ['index.html', 'Accueil'],
    'installation.md' => ['installation.html', 'Installation'],
    'fonctionnement.md' => ['fonctionnement.html', 'Fonctionnement'],
    'administration.md' => ['administration.html', 'Administration'],
    'extensions.md' => ['extensions.html', 'Extensions officielles'],
    'creer-un-plugin.md' => ['creer-un-plugin.html', 'Créer une extension'],
    'creer-un-theme.md' => ['creer-un-theme.html', 'Créer un thème'],
    'reference.md' => ['reference.html', 'Référence'],
    'securite.md' => ['securite.html', 'Sécurité'],
    'contribuer.md' => ['contribuer.html', 'Contribuer'],
    'TROUBLESHOOTING_PUBLIC_HTML.md' => ['TROUBLESHOOTING_PUBLIC_HTML.html', 'Hébergement mutualisé'],
];

$environment = new Environment([
    'html_input' => 'allow',
    'allow_unsafe_links' => false,
]);
$environment->addExtension(new CommonMarkCoreExtension);
$environment->addExtension(new GithubFlavoredMarkdownExtension);
$converter = new MarkdownConverter($environment);

$template = (string) file_get_contents(__DIR__.'/template.html');

foreach ($pages as $source => [$output, $label]) {
    $markdown = str_replace("\r\n", "\n", (string) file_get_contents($docsDir.'/'.$source));

    $html = $converter->convert($markdown)->getContent();
    $html = addHeadingAnchors($html);
    $html = rewriteLinks($html, $pages);

    $title = preg_match('/^#\s+(.+)$/m', $markdown, $m) === 1 ? trim($m[1]) : $label;
    if (! str_contains($title, 'LCMS Core')) {
        $title .= ' — Documentation LCMS Core';
    }

    $navigation = '';
    foreach ($pages as $navSource => [$navOutput, $navLabel]) {
        $current = $navSource === $source ? ' aria-current="page"' : '';
        $navigation .= sprintf("            <li><a href=\"%s\"%s>%s</a></li>\n", $navOutput, $current, htmlspecialchars($navLabel));
    }

    $page = strtr($template, [
        '{{title}}' => htmlspecialchars($title),
        '{{navigation}}' => rtrim($navigation, "\n"),
        '{{content}}' => rtrim($html, "\n"),
        '{{source}}' => REPOSITORY_URL.'/blob/main/docs/'.$source,
        '{{repository}}' => REPOSITORY_URL,
    ]);

    file_put_contents($docsDir.'/'.$output, $page);
    echo "docs/{$output}\n";
}

/**
 * Give h2-h4 the same ids as GitHub does for Markdown headings, so links such as
 * "installation.md#5-activer-des-extensions" work both on GitHub and on the site.
 */
function addHeadingAnchors(string $html): string
{
    $used = [];

    return (string) preg_replace_callback('/<h([2-4])>(.*?)<\/h\1>/s', function (array $m) use (&$used): string {
        $text = html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $slug = mb_strtolower($text, 'UTF-8');
        $slug = (string) preg_replace('/[^\p{L}\p{N}\s_-]/u', '', $slug);
        $slug = (string) preg_replace('/\s/u', '-', $slug);

        $id = $slug;
        if (isset($used[$slug])) {
            $id = $slug.'-'.$used[$slug];
        }
        $used[$slug] = ($used[$slug] ?? 0) + 1;

        return sprintf('<h%1$s id="%2$s"><a class="anchor" href="#%2$s" aria-hidden="true">#</a>%3$s</h%1$s>', $m[1], htmlspecialchars($id), $m[2]);
    }, $html);
}

/**
 * Point Markdown links to the generated pages, and links outside docs/ to the repository.
 *
 * @param  array<string, array{0: string, 1: string}>  $pages
 */
function rewriteLinks(string $html, array $pages): string
{
    return (string) preg_replace_callback('/href="([^"#?]*)([^"]*)"/', function (array $m) use ($pages): string {
        [$all, $path, $suffix] = $m;

        if ($path === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $path) === 1) {
            return $all; // anchor only, or absolute URL (https:, mailto:…)
        }

        if (isset($pages[$path])) {
            return 'href="'.$pages[$path][0].$suffix.'"';
        }

        if ($path === './' || $path === '.') {
            return 'href="'.REPOSITORY_URL.'/tree/main/docs"';
        }

        if (str_starts_with($path, '../')) {
            $target = substr($path, 3);
            $kind = str_ends_with($target, '/') || ! str_contains(basename($target), '.') ? 'tree' : 'blob';

            return 'href="'.REPOSITORY_URL.'/'.$kind.'/main/'.rtrim($target, '/').$suffix.'"';
        }

        return $all; // other files of docs/ (images…), served as they are
    }, $html);
}
