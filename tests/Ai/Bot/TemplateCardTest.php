<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot;

use Larmias\Ai\Bot\Reply\TemplateCard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function json_encode;

use const JSON_THROW_ON_ERROR;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class TemplateCardTest extends TestCase
{
    public function testTextNoticeBuildsProtocolPayload(): void
    {
        $card = TemplateCard::textNotice()
            ->source('https://example.test/icon.png', '来源', 2)
            ->mainTitle('审批通知', '来自报销流程')
            ->emphasisContent('待处理')
            ->subTitleText('请及时处理')
            ->addHorizontalContent('申请人', '张三')
            ->addHorizontalContent('金额', '1200 元')
            ->addJump('查看详情', 'https://example.test/detail')
            ->cardAction(1, 'https://example.test/detail')
            ->taskId('task-1');

        $data = $card->toArray();

        self::assertSame('text_notice', $data['card_type']);
        self::assertSame(['icon_url' => 'https://example.test/icon.png', 'desc' => '来源', 'desc_color' => 2], $data['source']);
        self::assertSame(['title' => '审批通知', 'desc' => '来自报销流程'], $data['main_title']);
        self::assertSame(['title' => '待处理'], $data['emphasis_content']);
        self::assertSame('请及时处理', $data['sub_title_text']);
        self::assertCount(2, $data['horizontal_content_list']);
        self::assertSame('张三', $data['horizontal_content_list'][0]['value']);
        self::assertSame('查看详情', $data['jump_list'][0]['title']);
        self::assertSame(['type' => 1, 'url' => 'https://example.test/detail'], $data['card_action']);
        self::assertSame('task-1', $data['task_id']);
    }

    public function testNewsNoticeAndInteractionFields(): void
    {
        $news = TemplateCard::newsNotice()
            ->cardImage('https://example.test/cover.png', 1.5)
            ->imageTextArea('https://example.test/thumb.png', '标题', '描述')
            ->addVerticalContent('小节', '内容');

        self::assertSame(['url' => 'https://example.test/cover.png', 'aspect_ratio' => 1.5], $news->toArray()['card_image']);
        self::assertSame('https://example.test/thumb.png', $news->toArray()['image_text_area']['image_url']);

        $button = TemplateCard::buttonInteraction()
            ->buttonSelection('choice', [['id' => '1', 'text' => '选项一']], '请选择')
            ->addButton('确认', 'confirm', 2)
            ->submitButton('提交', 'submit');

        $data = $button->toArray();
        self::assertSame('choice', $data['button_selection']['question_key']);
        self::assertSame('confirm', $data['button_list'][0]['key']);
        self::assertSame('submit', $data['submit_button']['key']);

        $vote = TemplateCard::voteInteraction()
            ->checkbox('vote', [['id' => 'a', 'text' => 'A', 'is_checked' => true]], 1)
            ->submitButton('提交', 'submit');

        self::assertSame(1, $vote->toArray()['checkbox']['mode']);
        self::assertTrue($vote->toArray()['checkbox']['option_list'][0]['is_checked']);
    }

    public function testMultipleInteractionAndCustomMerge(): void
    {
        $card = TemplateCard::multipleInteraction()
            ->addSelection('first', [['id' => '1', 'text' => '一']])
            ->merge(['custom_field' => 'value']);

        self::assertSame('multiple_interaction', $card->cardType());
        self::assertSame('first', $card->toArray()['select_list'][0]['question_key']);
        self::assertSame('value', $card->toArray()['custom_field']);

        self::assertSame($card->toArray(), $card->jsonSerialize());
        self::assertSame(
            $card->toArray(),
            json_decode(json_encode($card, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR)
        );
    }

    public function testNormalizeOptionsAcceptsStrings(): void
    {
        $options = TemplateCard::normalizeOptions(['第一款', ['id' => 'b', 'text' => '第二款']]);

        self::assertSame(['id' => '0', 'text' => '第一款'], $options[0]);
        self::assertSame(['id' => 'b', 'text' => '第二款'], $options[1]);
    }

    public function testFeedbackAndCardTypeAccessors(): void
    {
        $card = TemplateCard::make('text_notice')->feedback('fb-1');

        self::assertSame('text_notice', $card->cardType());
        self::assertSame(['id' => 'fb-1'], $card->toArray()['feedback']);
    }
}
