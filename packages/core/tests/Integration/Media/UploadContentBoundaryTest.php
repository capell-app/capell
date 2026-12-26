<?php

declare(strict_types=1);

use Capell\Core\Exceptions\UploadContentRefusedException;
use Capell\Core\Models\Media;
use Capell\Core\Models\Page;
use Capell\Core\Support\Media\StorableUploadRule;
use Capell\Core\Support\Media\UploadContentPolicy;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

beforeEach(function (): void {
    Storage::fake('public');
});

it('refuses active content from a writer that skips the admin upload form', function (string $fileName, string $contents): void {
    $page = Page::factory()->createOne();
    $publicFiles = Storage::disk('public')->allFiles();

    expect(fn () => $page->addMedia(UploadedFile::fake()->createWithContent($fileName, $contents))->toMediaCollection('images'))
        ->toThrow(UploadContentRefusedException::class);

    expect(Media::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe($publicFiles);
})->with([
    'an HTML page' => ['account.html', '<script>fetch("/admin/users")</script>'],
    'an XML document with a stylesheet' => ['feed.xml', '<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="x.xsl"?><a/>'],
    'a file with no extension' => ['account', '<script>fetch("/admin/users")</script>'],
    'an HTML page behind a second extension' => ['account.html.vtt', '<script>fetch("/admin/users")</script>'],
    'a scripted SVG behind a second extension' => ['logo.svg.vtt', '<svg xmlns="http://www.w3.org/2000/svg"><script>fetch("/admin/users")</script></svg>'],
    'a scripted SVG named as a raster image' => ['logo.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>fetch("/admin/users")</script></svg>'],
]);

it('refuses an SVG that hides its script from a naive check', function (string $svg): void {
    $page = Page::factory()->createOne();
    $publicFiles = Storage::disk('public')->allFiles();

    expect(fn () => $page->addMedia(UploadedFile::fake()->createWithContent('logo.svg', $svg))->toMediaCollection('images'))
        ->toThrow(UploadContentRefusedException::class);

    expect(Storage::disk('public')->allFiles())->toBe($publicFiles);
})->with([
    'script in the XHTML namespace' => ['<svg xmlns="http://www.w3.org/2000/svg"><h:script xmlns:h="http://www.w3.org/1999/xhtml">fetch("/admin/users")</h:script></svg>'],
    'embedded HTML' => ['<svg xmlns="http://www.w3.org/2000/svg"><foreignObject><body xmlns="http://www.w3.org/1999/xhtml"><img src="x" onerror="fetch(1)"/></body></foreignObject></svg>'],
    'a script URL split by whitespace and a character reference' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="java&#10;script&#58;fetch(1)"><text y="10">open</text></a></svg>'],
    'an animation that assigns a script URL' => ['<svg xmlns="http://www.w3.org/2000/svg"><a href="#"><set attributeName="href" to="javascript:fetch(1)"/><text y="10">open</text></a></svg>'],
    'an entity standing in for the script URL' => ['<!DOCTYPE svg [<!ENTITY go "javascript:fetch(1)">]><svg xmlns="http://www.w3.org/2000/svg"><a href="&go;"><text y="10">open</text></a></svg>'],
    'a stylesheet instruction' => ['<?xml version="1.0"?><?xml-stylesheet type="text/xsl" href="payload.xsl"?><svg xmlns="http://www.w3.org/2000/svg"/>'],
    'an image read from the server' => ['<svg xmlns="http://www.w3.org/2000/svg"><image href="file:///etc/passwd" width="100" height="100"/></svg>'],
    'an image fetched from another host' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink"><image xlink:href="http://169.254.169.254/latest/meta-data/" width="1" height="1"/></svg>'],
    'an HTML data URL' => ['<svg xmlns="http://www.w3.org/2000/svg"><image href="data:text/html;base64,PHNjcmlwdD4="/></svg>'],
    'markup that is not well formed' => ['<svg xmlns="http://www.w3.org/2000/svg"><script>'],
]);

it('checks SVG files the way a browser reads them', function (string $svg, bool $accepted): void {
    $refusal = resolve(UploadContentPolicy::class)->refusalForUpload(UploadedFile::fake()->createWithContent('logo.svg', $svg));

    expect($refusal === null)->toBe($accepted);
})->with([
    'encoding' => ['<?xml version="1.0" encoding="UTF-7"?><svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', false],
    'another encoding' => ['<?xml version="1.0" encoding="iso-8859-1"?><svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1"/></svg>', true],
    'font' => ['<svg xmlns="http://www.w3.org/2000/svg"><style>@font-face{font-family:a;src:url("https://example.com/a.woff2")}</style><text y="10">a</text></svg>', false],
    'font in the file' => ['<svg xmlns="http://www.w3.org/2000/svg"><style>@font-face{font-family:a;src:url("data:font/woff2;base64,AAAA")}</style><text y="10">a</text></svg>', true],
    'fill' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1" fill="url(https://example.com/a.svg#b)"/></svg>', false],
    'fill in the file' => ['<svg xmlns="http://www.w3.org/2000/svg"><linearGradient id="fade"/><rect width="1" height="1" fill="url(\'#fade\')" transform="rotate(4)"/></svg>', true],
    'style' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1" style="fill:url(/a.svg#b)"/></svg>', false],
    'style, written another way' => ['<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1" style="fill:\\75 rl(https://example.com/a.svg#b)"/></svg>', false],
    'style sheet, written another way' => ['<svg xmlns="http://www.w3.org/2000/svg"><style>@\\69mport "https://example.com/a.css";</style></svg>', false],
    'named character' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg xmlns="http://www.w3.org/2000/svg" aria-label="Capell &copy; 2026"><rect width="1" height="1"/></svg>', false],
    'usual characters' => ['<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg xmlns="http://www.w3.org/2000/svg" aria-label="Bed &amp; Breakfast &#169; 2026"><rect width="1" height="1"/></svg>', true],
    'path of the file on a computer' => ['<svg xmlns="http://www.w3.org/2000/svg" xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" inkscape:export-filename="C:\\40\\logo (1).png"><rect width="1" height="1"/></svg>', true],
]);

it('says that a font or picture has to be in the SVG file', function (string $locale, string $words): void {
    app()->setLocale($locale);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg"><rect width="1" height="1" fill="url(https://example.com/a.svg#b)"/></svg>';

    expect(resolve(UploadContentPolicy::class)->refusalForUpload(UploadedFile::fake()->createWithContent('logo.svg', $svg))?->getMessage())
        ->toContain('logo.svg')
        ->toContain($words);
})->with([
    'English' => ['en', 'a font or picture that is not in the file'],
    'German' => ['de', 'eine Schrift oder ein Bild, das nicht in der Datei liegt'],
]);

it('accepts a design-tool SVG that is only a drawing', function (): void {
    $svg = <<<'SVG_WRAP'
    <?xml version="1.0" encoding="UTF-8"?>
    <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">
    <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" xmlns:inkscape="http://www.inkscape.org/namespaces/inkscape" viewBox="0 0 24 24" inkscape:version="1.3">
      <defs>
        <style>.mark{fill:url(#fade);stroke:#0f766e}</style>
        <linearGradient id="fade"><stop offset="0" stop-color="#0f766e"/><stop offset="1" stop-color="#134e4a"/></linearGradient>
        <path id="shape" d="M2 2h20v20H2z"/>
      </defs>
      <use xlink:href="#shape" class="mark"/>
      <image href="data:image/png;base64,iVBORw0KGgo=" width="1" height="1"/>
      <animate attributeName="opacity" values="0;1" dur="1s"/>
    </svg>
    SVG_WRAP;

    // Judged by the form rule: storing it would hand the drawing to whichever
    // image converter the host has installed, which is not what this covers.
    $validator = Validator::make(
        ['logo' => UploadedFile::fake()->createWithContent('logo.svg', $svg)],
        ['logo' => [new StorableUploadRule]],
    );

    expect($validator->passes())->toBeTrue();
});

it('keeps document types refused when a host adds them to the allow-list', function (): void {
    config()->set('capell.media.uploads.allowed_extensions', ['html', 'glb']);
    $page = Page::factory()->createOne();

    expect(fn () => $page->addMedia(UploadedFile::fake()->createWithContent('account.html', '<script>fetch(1)</script>'))->toMediaCollection('images'))
        ->toThrow(UploadContentRefusedException::class);

    $model = $page->addMedia(UploadedFile::fake()->createWithContent('chair.glb', 'glTF'))->toMediaCollection('images');

    expect($model->file_name)->toEndWith('.glb');
});

it('refuses a photo that does not open, in every upload box', function (string $name, string $contents): void {
    $validator = Validator::make(
        ['photo' => UploadedFile::fake()->createWithContent($name, $contents)],
        ['photo' => [new StorableUploadRule]],
    );

    expect($validator->errors()->first('photo'))->toBe('"' . $name . '" was not uploaded: it is damaged or is not a photo. Open it on your computer, save it again as a JPG or PNG and upload that.');
})->with([
    'text' => ['notes.jpg', 'only words'],
    'nothing' => ['empty.png', ''],
    'the first bytes of a photo' => ['cut.JPEG', "\xFF\xD8\xFF\xE0"],
]);

it('accepts a photo that opens, and leaves kinds that PHP cannot read to the browser', function (string $name, string $contents): void {
    expect(resolve(UploadContentPolicy::class)->refusalForUpload(UploadedFile::fake()->createWithContent($name, $contents)))->toBeNull();
})->with([
    'a photo' => fn (): array => ['photo.png', (string) UploadedFile::fake()->image('photo.png')->getContent()],
    'a photo under the name of another kind' => fn (): array => ['photo.jpg', (string) UploadedFile::fake()->image('photo.png')->getContent()],
    'a photo from a phone' => ['photo.heic', 'ftypheic'],
    'a document' => ['notes.txt', 'only words'],
]);
