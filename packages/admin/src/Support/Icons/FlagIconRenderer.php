<?php

declare(strict_types=1);

namespace Capell\Admin\Support\Icons;

use Capell\Admin\Contracts\Support\FlagIconRenderer as FlagIconRendererContract;
use Illuminate\Support\HtmlString;
use Illuminate\View\ComponentAttributeBag;
use Override;

class FlagIconRenderer implements FlagIconRendererContract
{
    /**
     * The only subdivision flags emoji define. Each is a black flag followed by
     * the subdivision code as invisible tag letters and a cancel tag; a bare
     * black flag on its own is a generic flag that names no country.
     *
     * @var list<string>
     */
    private const array SUBDIVISION_FLAGS = ['gb-eng', 'gb-sct', 'gb-wls'];

    /**
     * @param  array<string, mixed>  $attributes
     */
    #[Override]
    public function render(?string $flag, ?string $label = null, string $style = '4x3', array $attributes = []): HtmlString
    {
        $flagLabel = $this->flagLabel($flag);
        $attributeBag = (new ComponentAttributeBag)->merge($attributes);

        if ($flagLabel === '') {
            return new HtmlString('');
        }

        return new HtmlString(sprintf(
            '<span %s role="img" aria-label="%s">%s</span>',
            $attributeBag->class(['inline-flex shrink-0 items-center justify-center text-base leading-none']),
            e($this->fallbackLabel($flag, $label)),
            e($flagLabel),
        ));
    }

    public function fallbackLabel(?string $flag, ?string $label = null): string
    {
        if (is_string($label) && trim($label) !== '') {
            return trim($label);
        }

        if (! is_string($flag) || trim($flag) === '') {
            return '';
        }

        return strtoupper(trim(preg_replace('/\A(?:flag-)?(?:1x1|4x3)-/', '', strtolower($flag)) ?? ''));
    }

    private function flagLabel(?string $flag): string
    {
        $code = strtolower($this->normaliseFlagCode($flag));

        if ($code === '') {
            return '';
        }

        if (in_array($code, self::SUBDIVISION_FLAGS, true)) {
            return $this->subdivisionFlag($code);
        }

        $countryCode = strtoupper($code);

        if (! preg_match('/\A[A-Z]{2}\z/', $countryCode)) {
            return strtoupper($code);
        }

        return mb_chr(0x1F1E6 + ord($countryCode[0]) - ord('A'))
            . mb_chr(0x1F1E6 + ord($countryCode[1]) - ord('A'));
    }

    private function subdivisionFlag(string $code): string
    {
        $flag = "\u{1F3F4}";

        foreach (str_split(str_replace('-', '', $code)) as $letter) {
            $flag .= mb_chr(0xE0000 + ord($letter));
        }

        return $flag . "\u{E007F}";
    }

    private function normaliseFlagCode(?string $flag): string
    {
        if (! is_string($flag) || trim($flag) === '') {
            return '';
        }

        return trim(preg_replace('/\A(?:flag-)?(?:1x1|4x3)-/', '', strtolower($flag)) ?? '');
    }
}
