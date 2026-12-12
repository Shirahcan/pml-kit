<?php

namespace Shirahcan\Pml\Tests\Channel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Shirahcan\Pml\Channel\ChannelChecks;

/** The converter's channel checks (growth templates mirror C1): the reference's lists, weight for weight. */
final class ChannelChecksTest extends TestCase
{
    private const CTX = ['brand' => 'Portify', 'domain' => 'portify.shirah.co', 'official_hosts' => ['canada.ca', 'gc.ca']];

    /** @return array<string, array{string}> */
    public static function channels(): array
    {
        return array_combine(array_keys(ChannelChecks::CHANNELS), array_map(fn ($c) => [$c], array_keys(ChannelChecks::CHANNELS)));
    }

    #[DataProvider('channels')]
    public function test_every_list_weighs_exactly_100_and_an_empty_piece_scores_low(string $channel): void
    {
        $result = ChannelChecks::for($channel, [], self::CTX);
        $weights = array_sum(array_map(fn ($g) => array_sum(array_column($g['items'], 'weight')), $result['groups']));

        $this->assertSame(100, $weights);
        $this->assertLessThan(ChannelChecks::PASS, $result['score']);
        foreach ($result['groups'] as $g) {
            foreach ($g['items'] as $i) {
                $this->assertContains(rtrim($i['field'], '[]'), array_map(fn ($k) => rtrim($k, '[]'), ChannelChecks::CHANNELS[$channel]), "{$channel}: {$i['label']} points at a real field");
            }
        }
    }

    public function test_google_refuses_a_phone_number_an_email_and_a_promise_and_passes_a_clean_update(): void
    {
        $clean = [
            'kind' => 'Update',
            'text' => 'Employers in Toronto: Job Bank has updated its wage data this fall, so check that the wage you pay still meets the prevailing wage. '
                .str_repeat('Book a wage and file review with a licensed consultant at our office or online, and bring your current offers. ', 3),
            'button' => 'Book', 'link' => 'https://portify.shirah.co/match',
            'image_url' => 'https://cdn.example/office.png', 'image_alt' => 'A consultant meeting an employer',
        ];
        $this->assertSame(100, ChannelChecks::for(ChannelChecks::GOOGLE_POST, $clean, self::CTX)['score']);

        $bad = ['text' => $clean['text'].' Call 416-555-0199 or write to hello@portify.example. Approval guaranteed.'] + $clean;
        $labels = self::labels(ChannelChecks::for(ChannelChecks::GOOGLE_POST, $bad, self::CTX));
        $this->assertFalse($labels['No phone number in the text']);
        $this->assertFalse($labels['No email address in the text']);
        $this->assertFalse($labels['No promise of approval']);

        $offer = ['kind' => 'Offer', 'link' => 'https://elsewhere.example/x'] + $clean;
        $labels = self::labels(ChannelChecks::for(ChannelChecks::GOOGLE_POST, $offer, self::CTX));
        $this->assertFalse($labels['Offer or event has a title of 58 characters or fewer']);
        $this->assertFalse($labels['Link goes to portify.shirah.co']);
    }

    public function test_a_four_sentence_paragraph_fails_the_article_and_the_link_back_needs_the_products_domain(): void
    {
        $article = [
            'problem' => 'One. Two. Three. Four.',
            'sections' => [['heading' => 'A', 'body' => 'Short.']],
            'source_url' => 'https://portify.shirah.co/blog/express-entry',
        ];
        $labels = self::labels(ChannelChecks::for(ChannelChecks::LINKEDIN_ARTICLE, $article, self::CTX));
        $this->assertFalse($labels['Short paragraphs: none over 3 sentences or 70 words']);
        $this->assertTrue($labels['Links back to the blog post']);

        $labels = self::labels(ChannelChecks::for(ChannelChecks::LINKEDIN_ARTICLE, $article, []));
        $this->assertFalse($labels['Links back to the blog post'], 'no domain given: never assumed');
    }

    public function test_the_linkedin_post_needs_an_official_source_names_the_brand_and_sees_verify(): void
    {
        $post = ['data_stat' => '95,000', 'data_source' => 'https://www.canada.ca/en/levels.html', 'portify' => 'Portify matches you with a licensed consultant.', 'question' => 'Which number do you watch?', 'hook' => 'A [VERIFY: figure] here'];
        $result = ChannelChecks::for(ChannelChecks::LINKEDIN_POST, $post, self::CTX);
        $labels = self::labels($result);

        $this->assertTrue($labels['Data point has an official source']);
        $this->assertTrue($labels['Where Portify fits names Portify']);
        $this->assertTrue($labels['Ends with a question']);
        $this->assertFalse($labels['No [VERIFY left']);
        $this->assertTrue($result['verify_open']);

        $this->assertFalse(self::labels(ChannelChecks::for(ChannelChecks::LINKEDIN_POST, ['data_source' => 'https://blog.example/stat'] + $post, self::CTX))['Data point has an official source']);
    }

    public function test_an_unknown_channel_is_refused_by_name(): void
    {
        $this->expectExceptionMessage('Unknown channel "tiktok"');
        ChannelChecks::for('tiktok', []);
    }

    /** @return array<string, bool> */
    private static function labels(array $result): array
    {
        return array_column(array_merge(...array_column($result['groups'], 'items')), 'ok', 'label');
    }
}
