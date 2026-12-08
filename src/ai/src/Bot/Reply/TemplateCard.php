<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Reply;

use JsonSerializable;

use function array_filter;
use function array_merge;
use function array_values;
use function is_array;
use function is_string;

/**
 * 模板卡片构建器。
 *
 * 支持 text_notice / news_notice / button_interaction / vote_interaction /
 * multiple_interaction 五种卡片类型，字段命名与企微协议保持一致，
 * 未覆盖的字段可通过 merge() 直接透传。
 */
final class TemplateCard implements JsonSerializable
{
    public const TYPE_TEXT_NOTICE = 'text_notice';

    public const TYPE_NEWS_NOTICE = 'news_notice';

    public const TYPE_BUTTON_INTERACTION = 'button_interaction';

    public const TYPE_VOTE_INTERACTION = 'vote_interaction';

    public const TYPE_MULTIPLE_INTERACTION = 'multiple_interaction';

    /** @var array<string, mixed> */
    private array $data = [];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(string $cardType, array $data = [])
    {
        // 左操作数优先：显式传入的 $cardType 不会被 $data['card_type'] 覆盖
        $this->data = ['card_type' => $cardType] + $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function make(string $cardType, array $data = []): self
    {
        return new self($cardType, $data);
    }

    public static function textNotice(): self
    {
        return new self(self::TYPE_TEXT_NOTICE);
    }

    public static function newsNotice(): self
    {
        return new self(self::TYPE_NEWS_NOTICE);
    }

    public static function buttonInteraction(): self
    {
        return new self(self::TYPE_BUTTON_INTERACTION);
    }

    public static function voteInteraction(): self
    {
        return new self(self::TYPE_VOTE_INTERACTION);
    }

    public static function multipleInteraction(): self
    {
        return new self(self::TYPE_MULTIPLE_INTERACTION);
    }

    /**
     * 卡片来源样式。
     */
    public function source(?string $iconUrl = null, ?string $desc = null, ?int $descColor = null): self
    {
        $source = $this->filter([
            'icon_url' => $iconUrl,
            'desc' => $desc,
            'desc_color' => $descColor,
        ]);

        if ($source !== []) {
            $this->data['source'] = $source;
        }

        return $this;
    }

    /**
     * 右上角更多操作。
     *
     * @param array<int, array{text: string, key: string}> $actions
     */
    public function actionMenu(string $desc, array $actions): self
    {
        $this->data['action_menu'] = ['desc' => $desc, 'action_list' => array_values($actions)];

        return $this;
    }

    public function mainTitle(?string $title = null, ?string $desc = null): self
    {
        $this->data['main_title'] = $this->filter(['title' => $title, 'desc' => $desc]);

        return $this;
    }

    public function emphasisContent(?string $title = null, ?string $desc = null): self
    {
        $this->data['emphasis_content'] = $this->filter(['title' => $title, 'desc' => $desc]);

        return $this;
    }

    /**
     * 引用文献样式。
     *
     * @param array<string, mixed> $area
     */
    public function quoteArea(array $area): self
    {
        $this->data['quote_area'] = $area;

        return $this;
    }

    public function subTitleText(string $text): self
    {
        $this->data['sub_title_text'] = $text;

        return $this;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function horizontalContentList(array $items): self
    {
        $this->data['horizontal_content_list'] = array_values($items);

        return $this;
    }

    public function addHorizontalContent(string $keyname, ?string $value = null, ?string $url = null, ?string $userId = null): self
    {
        $item = $this->filter([
            'keyname' => $keyname,
            'value' => $value,
            'url' => $url,
            'userid' => $userId,
        ]);

        $this->data['horizontal_content_list'][] = $item;

        return $this;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function jumpList(array $items): self
    {
        $this->data['jump_list'] = array_values($items);

        return $this;
    }

    public function addJump(string $title, ?string $url = null, ?string $appid = null, ?string $pagepath = null, ?string $question = null): self
    {
        $item = $this->filter([
            'title' => $title,
            'url' => $url,
            'appid' => $appid,
            'pagepath' => $pagepath,
            'question' => $question,
        ]);

        $this->data['jump_list'][] = $item;

        return $this;
    }

    public function cardAction(int $type, ?string $url = null, ?string $appid = null, ?string $pagepath = null): self
    {
        $this->data['card_action'] = $this->filter([
            'type' => $type,
            'url' => $url,
            'appid' => $appid,
            'pagepath' => $pagepath,
        ]);

        return $this;
    }

    public function cardImage(string $url, ?float $aspectRatio = null): self
    {
        $this->data['card_image'] = $this->filter(['url' => $url, 'aspect_ratio' => $aspectRatio]);

        return $this;
    }

    public function imageTextArea(
        string $imageUrl,
        ?string $title = null,
        ?string $desc = null,
        ?string $url = null,
        int $type = 0,
    ): self {
        $this->data['image_text_area'] = $this->filter([
            'type' => $type,
            'url' => $url,
            'title' => $title,
            'desc' => $desc,
            'image_url' => $imageUrl,
        ]);

        return $this;
    }

    /**
     * @param array<int, array<string, mixed>> $items
     */
    public function verticalContentList(array $items): self
    {
        $this->data['vertical_content_list'] = array_values($items);

        return $this;
    }

    public function addVerticalContent(string $title, ?string $desc = null): self
    {
        $this->data['vertical_content_list'][] = $this->filter(['title' => $title, 'desc' => $desc]);

        return $this;
    }

    /**
     * 下拉选择器（button_interaction）。
     *
     * @param array<int, array{id: string, text: string}> $options
     */
    public function buttonSelection(string $questionKey, array $options, ?string $title = null, ?string $selectedId = null, ?bool $disable = null): self
    {
        $this->data['button_selection'] = $this->filter([
            'question_key' => $questionKey,
            'title' => $title,
            'selected_id' => $selectedId,
            'disable' => $disable,
            'option_list' => array_values($options),
        ]);

        return $this;
    }

    /**
     * @param array<int, array<string, mixed>> $buttons
     */
    public function buttonList(array $buttons): self
    {
        $this->data['button_list'] = array_values($buttons);

        return $this;
    }

    public function addButton(string $text, string $key, ?int $style = null): self
    {
        $this->data['button_list'][] = $this->filter([
            'text' => $text,
            'style' => $style,
            'key' => $key,
        ]);

        return $this;
    }

    /**
     * 选择题样式（vote_interaction）。
     *
     * @param array<int, array{id: string, text: string, is_checked?: bool}> $options
     */
    public function checkbox(string $questionKey, array $options, int $mode = 0, ?bool $disable = null): self
    {
        $this->data['checkbox'] = $this->filter([
            'question_key' => $questionKey,
            'mode' => $mode,
            'disable' => $disable,
            'option_list' => array_values($options),
        ]);

        return $this;
    }

    /**
     * 下拉选择器列表（multiple_interaction）。
     *
     * @param array<int, array<string, mixed>> $selects
     */
    public function selectionList(array $selects): self
    {
        $this->data['select_list'] = array_values($selects);

        return $this;
    }

    /**
     * @param array<int, array{id: string, text: string}> $options
     */
    public function addSelection(string $questionKey, array $options, ?string $title = null, ?string $selectedId = null): self
    {
        $this->data['select_list'][] = $this->filter([
            'question_key' => $questionKey,
            'title' => $title,
            'selected_id' => $selectedId,
            'option_list' => array_values($options),
        ]);

        return $this;
    }

    public function submitButton(string $text, string $key): self
    {
        $this->data['submit_button'] = ['text' => $text, 'key' => $key];

        return $this;
    }

    public function taskId(string $taskId): self
    {
        $this->data['task_id'] = $taskId;

        return $this;
    }

    /**
     * 反馈标识，首次回复时设置。
     */
    public function feedback(string $feedbackId): self
    {
        $this->data['feedback'] = ['id' => $feedbackId];

        return $this;
    }

    /**
     * 透传协议新增字段。
     *
     * @param array<string, mixed> $data
     */
    public function merge(array $data): self
    {
        $this->data = array_merge($this->data, $data);

        return $this;
    }

    public function cardType(): string
    {
        return is_string($this->data['card_type'] ?? null) ? $this->data['card_type'] : self::TYPE_TEXT_NOTICE;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->data;
    }

    /**
     * 把字符串列表转成协议要求的 {id, text} 结构，便于快速构造选项。
     *
     * @param array<int, array{id?: string, text?: string}|string> $options
     * @return array<int, array<string, mixed>>
     */
    public static function normalizeOptions(array $options): array
    {
        $result = [];

        foreach ($options as $index => $option) {
            if (is_string($option)) {
                $result[] = ['id' => (string) $index, 'text' => $option];

                continue;
            }

            if (is_array($option)) {
                $result[] = array_filter(
                    $option,
                    static fn (mixed $value): bool => $value !== null
                );
            }
        }

        return array_values($result);
    }

    /**
     * 去掉值为 null 的字段，避免协议侧把 null 当非法值。
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function filter(array $data): array
    {
        return array_filter($data, static fn (mixed $value): bool => $value !== null);
    }
}
