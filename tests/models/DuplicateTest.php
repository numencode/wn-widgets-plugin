<?php

declare(strict_types=1);

namespace NumenCode\Widgets\Tests\Models;

use NumenCode\Widgets\Models\FeatureGroup;
use NumenCode\Widgets\Models\WidgetGroup;
use NumenCode\Widgets\Tests\WidgetsTestCase;
use Winter\Translate\Classes\Translator;
use Winter\Translate\Models\Locale;

class DuplicateTest extends WidgetsTestCase
{
    protected function reload(WidgetGroup $group): WidgetGroup
    {
        return $group::withUnpublished()->with(['items' => fn ($query) => $query->withUnpublished()])->find($group->id);
    }

    public function testEveryTypeIsCopiedWithAllItemsInOrder(): void
    {
        foreach (self::TYPES as $code => [$groupClass, , , , $data]) {
            $group = $this->makeGroup($groupClass, [
                ['title' => 'First'] + $data,
                ['title' => 'Second', 'is_published' => false] + $data,
            ], ['title' => 'Original', 'content' => '<p>Intro</p>', 'is_published' => false]);

            $copy = $this->reload($group->duplicate());

            $this->assertNotSame($group->id, $copy->id, $code);
            $this->assertSame('Original (copy)', $copy->title, $code);
            $this->assertSame('<p>Intro</p>', $copy->content, $code);
            $this->assertFalse($copy->is_published, $code);
            $this->assertSame(['First', 'Second'], $copy->items->pluck('title')->all(), $code);
            $this->assertSame([true, false], $copy->items->pluck('is_published')->all(), $code);
            $this->assertSame([], array_intersect($group->items->modelKeys(), $copy->items->modelKeys()), $code);

            foreach ($data as $attribute => $value) {
                $this->assertSame($value, $copy->items->first()->$attribute, $code);
            }

            $original = $this->reload($group);
            $this->assertSame('Original', $original->title, $code);
            $this->assertSame($group->items->modelKeys(), $original->items->modelKeys(), 'The original keeps its items');
        }
    }

    public function testLongTitlesFitTheColumn(): void
    {
        $copy = $this->makeGroup(FeatureGroup::class, [], ['title' => str_repeat('č', 255)])->duplicate();

        $this->assertLessThanOrEqual(255, mb_strlen($copy->title));
        $this->assertStringEndsWith(' (copy)', $copy->title);
    }

    /**
     * @dataProvider backendLocales
     */
    public function testTranslationsAreCopied(string $backendLocale): void
    {
        if (!class_exists(\Winter\Translate\Plugin::class)) {
            $this->markTestSkipped('Winter.Translate is not installed.');
        }

        Locale::unguarded(fn () => Locale::firstOrCreate(['code' => 'sl'], ['name' => 'Slovenian', 'is_enabled' => true]));
        Locale::clearCache();

        $group = $this->makeGroup(FeatureGroup::class, [
            ['title' => 'Item', 'RLTranslate' => ['sl' => ['title' => 'Vnos']]],
            ['title' => 'Untranslated'],
        ], ['title' => 'Group']);
        $group->setAttributeTranslated('title', 'Skupina', 'sl');
        $group->setAttributeTranslated('content', '<p>Vsebina</p>', 'sl');
        $group->save();

        Translator::instance()->setLocale($backendLocale, false);

        try {
            $copy = $this->reload($this->reload($group)->duplicate());
            $original = $this->reload($group);
        } finally {
            Translator::instance()->setLocale('en', false);
        }

        $this->assertSame('Group (copy)', $copy->getAttributeTranslated('title', 'en'));
        $this->assertSame('Skupina (kopija)', $copy->getAttributeTranslated('title', 'sl'));
        $this->assertSame('<p>Vsebina</p>', $copy->getAttributeTranslated('content', 'sl'));
        $this->assertSame('Item', $copy->items[0]->getAttributeTranslated('title', 'en'));
        $this->assertSame('Vnos', $copy->items[0]->getAttributeTranslated('title', 'sl'));
        $this->assertSame([], $copy->items[1]->getTranslateAttributes('sl'));

        $this->assertSame('Skupina', $original->getAttributeTranslated('title', 'sl'));
        $this->assertSame('Vnos', $original->items[0]->getAttributeTranslated('title', 'sl'));
    }

    /**
     * @return array<string, array{string}>
     */
    public function backendLocales(): array
    {
        return ['default language' => ['en'], 'another language' => ['sl']];
    }
}
