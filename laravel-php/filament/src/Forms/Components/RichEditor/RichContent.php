<?php

namespace Filament\Forms\Components\RichEditor;

class RichContent
{
    private const array LINK_PROTOCOLS = ['http', 'https', 'mailto', 'tel'];

    protected bool $isJson = false;

    /** @var list<string> */
    protected array $linkProtocols = self::LINK_PROTOCOLS;

    public static function make(): static
    {
        return app(static::class);
    }

    public function json(bool $condition = true): static
    {
        $this->isJson = $condition;

        return $this;
    }

    public function isJson(): bool
    {
        return $this->isJson;
    }

    /** @param list<string> $protocols */
    public function linkProtocols(array $protocols): static
    {
        $this->linkProtocols = array_values(array_intersect(self::LINK_PROTOCOLS, $protocols));

        return $this;
    }

    /** @return list<string> */
    public function getLinkProtocols(): array
    {
        return $this->linkProtocols;
    }

    public function allowsLink(string $url): bool
    {
        if ($url === '' || preg_match('/[\p{Cc} \\\\]/u', $url) !== 0 || str_starts_with($url, '//')) {
            return false;
        }

        if (! preg_match('~^([^:/?#]*):~', $url, $matches)) {
            return true;
        }

        return in_array(strtolower($matches[1]), $this->getLinkProtocols(), true);
    }

    /** @param array<mixed> | string | null $content */
    public function getRenderer(array | string | null $content): RichContentRenderer
    {
        return RichContentRenderer::make($content)->richContent($this);
    }
}
