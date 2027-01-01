<?php

namespace Filament\Forms\Components\RichEditor;

use Closure;
use Filament\Context;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Upload;
use Illuminate\Http\Exceptions\HttpResponseException;
use LogicException;

class RichContent
{
    private const array LINK_PROTOCOLS = ['http', 'https', 'mailto', 'tel'];

    protected bool $isJson = false;

    protected ?Upload $upload = null;

    /** @var list<string> */
    protected array $linkProtocols = self::LINK_PROTOCOLS;

    /** @var array<string, string | TextColor> | null */
    protected ?array $textColors = null;

    protected bool $hasCustomTextColors = false;

    /** @var list<RichContentPlugin> */
    protected array $plugins = [];

    /** @var array<string, class-string<RichContentCustomBlock>> */
    protected array $customBlocks = [];

    /** @var array<string, list<class-string<RichContentCustomBlock>>> */
    protected array $groupedCustomBlocks = [];

    /** @var array<string, array<mixed> | Closure> */
    protected array $customBlockData = [];

    /** @var array<string, mixed> */
    protected array $mergeTags = [];

    /** @var array<string, string> */
    protected array $mergeTagLabels = [];

    /** @var array<string, MentionProvider> */
    protected array $mentionProviders = [];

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

    public function upload(?Upload $upload): static
    {
        $this->upload = $upload;

        return $this;
    }

    public function getUpload(): ?Upload
    {
        return $this->upload;
    }

    public function getFileAttachmentUrl(Context $context, string $id): ?string
    {
        try {
            return $this->getUpload()?->forAttachments(static fn (): bool => false)->resolveAttachmentUrl($context, $id);
        } catch (HttpResponseException $exception) {
            if (! in_array($exception->getResponse()->getStatusCode(), [403, 404, 422], true)) {
                throw $exception;
            }

            return null;
        }
    }

    /** @param array<string, string | TextColor> | null $colors */
    public function textColors(?array $colors): static
    {
        $this->textColors = $colors;

        return $this;
    }

    /** @return array<string, TextColor> */
    public function getTextColors(): array
    {
        $colors = [];

        foreach ($this->textColors ?? TextColor::getDefaults() as $name => $color) {
            $colors[$name] = $color instanceof TextColor ? $color : TextColor::make($color, $name);
        }

        return $colors;
    }

    public function customTextColors(bool $condition = true): static
    {
        $this->hasCustomTextColors = $condition;

        return $this;
    }

    public function hasCustomTextColors(): bool
    {
        return $this->hasCustomTextColors;
    }

    /** @param array<RichContentPlugin> $plugins */
    public function plugins(array $plugins): static
    {
        $this->plugins = [...$this->plugins, ...array_values($plugins)];

        return $this;
    }

    /** @return list<RichContentPlugin> */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    /** @param array<array-key, class-string<RichContentCustomBlock> | array<mixed> | Closure> | null $blocks */
    public function customBlocks(?array $blocks): static
    {
        $this->customBlocks = [];
        $this->customBlockData = [];
        $groups = ['' => []];

        foreach ($blocks ?? [] as $key => $value) {
            $grouped = is_array($value) && (! is_string($key) || ! is_a($key, RichContentCustomBlock::class, true));
            $group = $grouped && is_string($key) ? $key : '';

            foreach ($grouped ? $value : [$key => $value] as $name => $item) {
                $block = is_string($name) ? $name : $item;

                if (! is_string($block) || ! is_a($block, RichContentCustomBlock::class, true)) {
                    throw new LogicException('Register a `RichContentCustomBlock` class.');
                }

                $id = $block::getId();

                if (! self::isValidId($id) || isset($this->customBlocks[$id])) {
                    throw new LogicException('Each custom block needs a unique, non-empty ID.');
                }

                $this->customBlocks[$id] = $block;
                $groups[$group][] = $block;

                if (is_string($name)) {
                    if (! is_array($item) && ! $item instanceof Closure) {
                        throw new LogicException('Pass an array or a closure for the custom block data.');
                    }

                    $this->customBlockData[$id] = $item;
                }
            }
        }

        $this->groupedCustomBlocks = array_filter($groups);

        return $this;
    }

    /** @return array<string, class-string<RichContentCustomBlock>> */
    public function getCustomBlocks(): array
    {
        return $this->customBlocks;
    }

    /** @return array<string, list<class-string<RichContentCustomBlock>>> */
    public function getGroupedCustomBlocks(): array
    {
        return $this->groupedCustomBlocks;
    }

    /** @param array<string, mixed> $config */
    public function getCustomBlockHtml(string $id, array $config): ?string
    {
        $block = $this->customBlocks[$id] ?? null;
        $data = $this->customBlockData[$id] ?? [];

        if ($data instanceof Closure) {
            $data = $data() ?? [];
        }

        if (! is_array($data) || $data !== ($named = array_filter($data, is_string(...), ARRAY_FILTER_USE_KEY))) {
            throw new LogicException('Custom block data must be a string-keyed array.');
        }

        return $block === null ? null : $block::toHtml($config, $named);
    }

    /** @param array<string, mixed> | null $tags */
    public function mergeTags(?array $tags): static
    {
        $this->mergeTags = $tags ?? [];

        return $this;
    }

    /** @param array<string, string> | null $labels */
    public function mergeTagLabels(?array $labels): static
    {
        $this->mergeTagLabels = $labels ?? [];

        return $this;
    }

    /** @return array<string, string> */
    public function getMergeTags(): array
    {
        $names = array_map(strval(...), array_keys($this->mergeTags));

        return array_replace(array_combine($names, $names), $this->mergeTagLabels);
    }

    /**
     * @internal
     *
     * @return array<string, mixed>
     */
    public function getMergeTagValues(): array
    {
        return $this->mergeTags;
    }

    /** @param array<MentionProvider> | null $providers */
    public function mentions(?array $providers): static
    {
        $this->mentionProviders = [];

        foreach ($providers ?? [] as $provider) {
            $trigger = $provider->getTriggerCharacter();

            if (! self::isValidId($trigger) || isset($this->mentionProviders[$trigger])) {
                throw new LogicException('Each mention provider needs a unique, non-empty trigger character.');
            }

            $this->mentionProviders[$trigger] = $provider;
        }

        return $this;
    }

    /** @return array<string, MentionProvider> */
    public function getMentionProviders(): array
    {
        return $this->mentionProviders;
    }

    /** @internal */
    public static function isValidId(string $id): bool
    {
        return mb_trim($id) !== '' && preg_match('/[\p{Cc}\x{FFFD}]/u', $id) === 0;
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
