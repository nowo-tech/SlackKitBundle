<?php

declare(strict_types=1);

namespace Nowo\SlackKitBundle\Unfurl;

use InvalidArgumentException;
use Nowo\SlackKitBundle\BlockKit\BlockKitLimitException;
use Nowo\SlackKitBundle\BlockKit\Mrkdwn;

use function htmlspecialchars;
use function htmlspecialchars_decode;
use function preg_match;
use function preg_replace;
use function rtrim;
use function trim;

use const ENT_NOQUOTES;
use const ENT_SUBSTITUTE;

/**
 * The preview of one link (1.11): a title, an excerpt and optional link, footer and image. Built from host data that
 * may come from a page anyone can edit, so every field is cleaned on construction (invalid UTF-8 replaced, control
 * characters and invisible formatting characters such as bidi overrides and zero-width spaces dropped, length limited
 * with an ellipsis) and escaped for Slack mrkdwn (`&`, `<`, `>`) when sent, so a
 * crafted title can never produce `<!channel>`, a mention or a disguised link. The link and the image must be absolute
 * `https:` URLs.
 */
final readonly class SlackUnfurlCard
{
    /** Longest title, in characters. */
    public const MAX_TITLE = 150;

    /** Longest excerpt, in characters. */
    public const MAX_TEXT = 700;

    /** Longest footer, in characters. */
    public const MAX_FOOTER = 150;

    /** Cleaned title (not escaped). */
    public string $title;

    /** Cleaned excerpt (not escaped; may be empty). */
    public string $text;

    /** Cleaned footer (not escaped), or null. */
    public ?string $footer;

    /**
     * @param string $title page title (required; one line)
     * @param string $text excerpt (line breaks kept)
     * @param string|null $url link of the title (absolute `https:` URL)
     * @param string|null $footer small text under the card (one line)
     * @param string|null $imageUrl thumbnail (absolute `https:` URL)
     *
     * @throws InvalidArgumentException when the title is empty once cleaned
     * @throws BlockKitLimitException when the link or the image is not an absolute `https:` URL
     */
    public function __construct(
        string $title,
        string $text = '',
        public ?string $url = null,
        ?string $footer = null,
        public ?string $imageUrl = null,
    ) {
        $this->title = self::clean($title, self::MAX_TITLE, false);
        if ($this->title === '') {
            throw new InvalidArgumentException('An unfurl card needs a title.');
        }
        $this->text   = self::clean($text, self::MAX_TEXT, true);
        $cleanFooter  = $footer !== null ? self::clean($footer, self::MAX_FOOTER, false) : '';
        $this->footer = $cleanFooter !== '' ? $cleanFooter : null;
        if ($url !== null) {
            Mrkdwn::url($url);
        }
        if ($imageUrl !== null) {
            Mrkdwn::url($imageUrl);
        }
    }

    /**
     * The `chat.unfurl` entry of this card (a message attachment), every text escaped.
     *
     * @return array<string, string>
     */
    public function toUnfurl(): array
    {
        $title  = Mrkdwn::escape($this->title);
        $unfurl = ['fallback' => $title, 'title' => $title];
        if ($this->url !== null) {
            $unfurl['title_link'] = $this->url;
        }
        if ($this->text !== '') {
            $unfurl['text'] = Mrkdwn::escape($this->text);
        }
        if ($this->footer !== null) {
            $unfurl['footer'] = Mrkdwn::escape($this->footer);
        }
        if ($this->imageUrl !== null) {
            $unfurl['thumb_url'] = $this->imageUrl;
        }

        return $unfurl;
    }

    /**
     * Valid UTF-8, no control characters (line breaks only when `$multiline`) and no invisible formatting characters
     * (Unicode Cf: bidi overrides and isolates, zero-width spaces and joiners, byte order mark; audit ZLM-I4), trimmed
     * and cut to `$max` characters.
     */
    private static function clean(string $value, int $max, bool $multiline): string
    {
        $value = htmlspecialchars_decode(htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8'), ENT_NOQUOTES);
        $value = (string) preg_replace($multiline ? '/\r\n?/u' : '/[\r\n\t]+/u', $multiline ? "\n" : ' ', $value);
        $value = trim((string) preg_replace($multiline ? '/(?:[^\P{Cc}\n]|\p{Cf})+/u' : '/[\p{Cc}\p{Cf}]+/u', '', $value));
        if (preg_match('/^.{' . ($max + 1) . '}/us', $value) !== 1) {
            return $value;
        }
        preg_match('/^.{' . ($max - 1) . '}/us', $value, $cut);

        return rtrim($cut[0]) . '…';
    }
}
