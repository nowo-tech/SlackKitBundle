<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\BlockKit;

use Nowo\SlackKitBundle\Interaction\ButtonValueCodec;

use function array_map;
use function array_values;
use function count;
use function in_array;
use function mb_strlen;
use function mb_substr;
use function preg_match;
use function strlen;

/**
 * Block Kit builder (contract §9). Text arguments are escaped by default (pass `raw: true` only for text built with
 * {@see Mrkdwn}). Over-long text is truncated with an ellipsis; structural overflows throw
 * {@see BlockKitLimitException}. Pure: no I/O, no state.
 */
final class Blocks
{
    /** Blocks per message. */
    public const MAX_BLOCKS = 50;

    /** Section text length. */
    public const MAX_SECTION_TEXT = 3000;

    /** Header text length. */
    public const MAX_HEADER_TEXT = 150;

    /** Button text length. */
    public const MAX_BUTTON_TEXT = 75;

    /** Button value length. */
    public const MAX_VALUE = 2000;

    /** Elements per actions block. */
    public const MAX_ACTIONS = 25;

    /** Elements per context block. */
    public const MAX_CONTEXT = 10;

    /** Fields per section. */
    public const MAX_FIELDS = 10;

    /** Field text length. */
    public const MAX_FIELD_TEXT = 2000;

    /** Fallback text kept (Slack truncates longer texts). */
    public const MAX_FALLBACK_TEXT = 4000;

    /** Options per `static_select` (1.9). */
    public const MAX_OPTIONS = 100;

    /** Option text length (1.9). */
    public const MAX_OPTION_TEXT = 75;

    /** Option description length (1.9). */
    public const MAX_OPTION_DESCRIPTION = 75;

    /** Option value length (1.9): Slack's cap, so an `nsk1` option value carries little data. */
    public const MAX_OPTION_VALUE = 150;

    /** Select placeholder length (1.9). */
    public const MAX_PLACEHOLDER_TEXT = 150;

    /** `action_id` format. */
    public const ACTION_ID_PATTERN = '/^[a-z0-9_.]{1,64}$/';

    /**
     * A `section` with mrkdwn text, optionally with fields.
     *
     * @param list<string> $fields field texts (escaped unless `$raw`)
     *
     * @return array<string, mixed>
     */
    public static function section(string $text, bool $raw = false, array $fields = []): array
    {
        $block = ['type' => 'section', 'text' => self::mrkdwn($text, $raw, self::MAX_SECTION_TEXT)];
        if ($fields !== []) {
            if (count($fields) > self::MAX_FIELDS) {
                throw new BlockKitLimitException('A section holds at most 10 fields.');
            }
            $block['fields'] = array_map(static fn (string $field): array => self::mrkdwn($field, $raw, self::MAX_FIELD_TEXT), array_values($fields));
        }

        return $block;
    }

    /**
     * A `header` (plain text).
     *
     * @return array<string, mixed>
     */
    public static function header(string $text): array
    {
        return ['type' => 'header', 'text' => self::plain($text, self::MAX_HEADER_TEXT)];
    }

    /**
     * A `context` block of mrkdwn texts.
     *
     * @param list<string> $texts
     *
     * @return array<string, mixed>
     */
    public static function context(array $texts, bool $raw = false): array
    {
        if ($texts === [] || count($texts) > self::MAX_CONTEXT) {
            throw new BlockKitLimitException('A context block holds 1 to 10 elements.');
        }

        return ['type' => 'context', 'elements' => array_map(static fn (string $text): array => self::mrkdwn($text, $raw, self::MAX_FIELD_TEXT), array_values($texts))];
    }

    /**
     * A `divider`.
     *
     * @return array<string, mixed>
     */
    public static function divider(): array
    {
        return ['type' => 'divider'];
    }

    /**
     * An `actions` block.
     *
     * @param list<array<string, mixed>> $elements buttons from {@see self::button()} / {@see self::linkButton()},
     *                                             selects from {@see self::staticSelect()}
     *
     * @return array<string, mixed>
     */
    public static function actions(array $elements): array
    {
        if ($elements === [] || count($elements) > self::MAX_ACTIONS) {
            throw new BlockKitLimitException('An actions block holds 1 to 25 elements.');
        }

        return ['type' => 'actions', 'elements' => array_values($elements)];
    }

    /**
     * A button whose value was signed with {@see ButtonValueCodec::sign()}.
     *
     * @param string|null $style `primary`, `danger` or null
     * @param array{title: string, text: string, confirm: string, deny: string}|null $confirm confirmation dialog
     *
     * @return array<string, mixed>
     */
    public static function button(string $text, string $actionId, string $value, ?string $style = null, ?array $confirm = null): array
    {
        if (preg_match(self::ACTION_ID_PATTERN, $actionId) !== 1) {
            throw new BlockKitLimitException('An action id has 1-64 lowercase letters, digits, dots or underscores.');
        }
        if ($value === '' || strlen($value) > self::MAX_VALUE) {
            throw new BlockKitLimitException('A button value has 1-2000 characters.');
        }
        $button = ['type' => 'button', 'text' => self::plain($text, self::MAX_BUTTON_TEXT), 'action_id' => $actionId, 'value' => $value];
        if ($style !== null) {
            if (!in_array($style, ['primary', 'danger'], true)) {
                throw new BlockKitLimitException('A button style is primary or danger.');
            }
            $button['style'] = $style;
        }
        if ($confirm !== null) {
            $button['confirm'] = [
                'title'   => self::plain($confirm['title'], 100),
                'text'    => self::plain($confirm['text'], 300),
                'confirm' => self::plain($confirm['confirm'], 30),
                'deny'    => self::plain($confirm['deny'], 30),
            ];
        }

        return $button;
    }

    /**
     * A link button (opens a URL; Slack still sends a `block_actions` callback without a value).
     *
     * @return array<string, mixed>
     */
    public static function linkButton(string $text, string $url, string $actionId = 'nowo_slack_kit.link', bool $allowHttp = false): array
    {
        if (preg_match(self::ACTION_ID_PATTERN, $actionId) !== 1) {
            throw new BlockKitLimitException('An action id has 1-64 lowercase letters, digits, dots or underscores.');
        }

        return ['type' => 'button', 'text' => self::plain($text, self::MAX_BUTTON_TEXT), 'action_id' => $actionId, 'url' => Mrkdwn::url($url, $allowHttp)];
    }

    /**
     * An option of {@see self::staticSelect()} (1.9). The value must be an `nsk1` value signed with
     * {@see ButtonValueCodec::sign()} for the select's `action_id` (unsigned option values are always refused on a
     * click) and fit Slack's 150 characters: sign short data (an id or two) and the workspace.
     *
     * @return array{text: array{type: string, text: string, emoji: bool}, value: string, description?: array{type: string, text: string, emoji: bool}}
     */
    public static function option(string $text, string $value, ?string $description = null): array
    {
        if (strlen($value) > self::MAX_OPTION_VALUE || preg_match(ButtonValueCodec::VALUE_PATTERN, $value) !== 1) {
            throw new BlockKitLimitException('An option value is a signed nsk1 value of at most 150 characters.');
        }
        $option = ['text' => self::plain($text, self::MAX_OPTION_TEXT), 'value' => $value];
        if ($description !== null) {
            $option['description'] = self::plain($description, self::MAX_OPTION_DESCRIPTION);
        }

        return $option;
    }

    /**
     * A `static_select` menu (1.9) for an {@see self::actions()} or a section accessory. Its options come from
     * {@see self::option()}, signed for `$actionId`; Slack sends the picked one as `selected_option` and the bundle
     * routes it to the handler of `$actionId` like a button, with the option's signed data.
     *
     * @param list<array{text: array{type: string, text: string, emoji: bool}, value: string, description?: array{type: string, text: string, emoji: bool}}> $options 1 to 100 options with distinct values
     * @param string|null $placeholder text shown before a choice
     * @param array{text: array{type: string, text: string, emoji: bool}, value: string, description?: array{type: string, text: string, emoji: bool}}|null $initialOption one of `$options`, shown as selected
     *
     * @return array<string, mixed>
     */
    public static function staticSelect(string $actionId, array $options, ?string $placeholder = null, ?array $initialOption = null): array
    {
        if (preg_match(self::ACTION_ID_PATTERN, $actionId) !== 1) {
            throw new BlockKitLimitException('An action id has 1-64 lowercase letters, digits, dots or underscores.');
        }
        if ($options === [] || count($options) > self::MAX_OPTIONS) {
            throw new BlockKitLimitException('A static select holds 1 to 100 options.');
        }
        $values = [];
        foreach ($options as $option) {
            if (isset($values[$option['value']])) {
                throw new BlockKitLimitException('The options of a static select have distinct values.');
            }
            $values[$option['value']] = true;
        }
        $select = ['type' => 'static_select', 'action_id' => $actionId, 'options' => array_values($options)];
        if ($placeholder !== null) {
            $select['placeholder'] = self::plain($placeholder, self::MAX_PLACEHOLDER_TEXT);
        }
        if ($initialOption !== null) {
            if (!in_array($initialOption, $options, true)) {
                throw new BlockKitLimitException('The initial option of a static select is one of its options.');
            }
            $select['initial_option'] = $initialOption;
        }

        return $select;
    }

    /**
     * Truncates to `$max` characters with an ellipsis.
     */
    public static function truncate(string $text, int $max): string
    {
        return mb_strlen($text) > $max ? mb_substr($text, 0, $max - 1) . '…' : $text;
    }

    /**
     * @return array{type: string, text: string}
     */
    private static function mrkdwn(string $text, bool $raw, int $max): array
    {
        return ['type' => 'mrkdwn', 'text' => self::truncate($raw ? $text : Mrkdwn::escape($text), $max)];
    }

    /**
     * @return array{type: string, text: string, emoji: bool}
     */
    private static function plain(string $text, int $max): array
    {
        return ['type' => 'plain_text', 'text' => self::truncate($text, $max), 'emoji' => true];
    }
}
