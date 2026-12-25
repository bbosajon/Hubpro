<?php

namespace Tests\Feature\Security;

use App\Http\Requests\Admin\Product\ReviewReplyRequest;
use App\Http\Requests\Vendor\Review\ReplyRequest;
use App\Traits\EmailTemplateTrait;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReviewAndEmailEscapingTest extends TestCase
{
    private const PAYLOAD = "<script>alert(1)</script>line one<br>\nline two";

    public static function sinkViews(): array
    {
        return [
            'vendor reviews list' => ['resources/views/vendor-views/reviews/_review-modal.blade.php', "\$review['comment']"],
            'default review replies short reply' => ['resources/themes/default/web-views/partials/_review-replies.blade.php', 'Str::limit($plainReply, 180)'],
            'default review replies full reply' => ['resources/themes/default/web-views/partials/_review-replies.blade.php', '$plainReply'],
            'aster review replies' => ['resources/themes/theme_aster/theme-views/partials/_review-replies.blade.php', '$reviewReply->reply_text'],
        ];
    }

    #[Test]
    #[DataProvider('sinkViews')]
    public function sink_view_prints_the_value_escaped(string $view, string $expression): void
    {
        $source = file_get_contents(base_path($view));

        $this->assertStringContainsString('{!! nl2br(e(', $source);
        $this->assertStringContainsString($expression, $source);
        $this->assertDoesNotMatchRegularExpression('/\{!!\s*'.preg_quote($expression, '/').'\s*!!\}/', $source);
    }

    #[Test]
    public function sink_expression_renders_markup_as_text_and_keeps_line_breaks(): void
    {
        $html = Blade::render('{!! nl2br(e(strip_tags($value))) !!}', ['value' => self::PAYLOAD]);

        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('alert(1)line one', $html);
        $this->assertStringContainsString("<br />\nline two", $html);
        $this->assertStringNotContainsString('&lt;br', $html);

        $escaped = Blade::render('{!! nl2br(e(strip_tags($value))) !!}', ['value' => 'a &amp; b']);
        $this->assertStringContainsString('a &amp;amp; b', $escaped);
    }

    #[Test]
    public function vendor_and_admin_reply_requests_strip_tags_but_keep_line_breaks(): void
    {
        foreach ([ReplyRequest::class, ReviewReplyRequest::class] as $class) {
            $request = $class::create('/reply', 'POST', ['reply_text' => self::PAYLOAD]);
            $method = new \ReflectionMethod($request, 'prepareForValidation');
            $method->invoke($request);

            $this->assertSame("alert(1)line one\nline two", $request->input('reply_text'));
        }
    }

    #[Test]
    public function mail_template_values_are_escaped_in_the_body_and_not_in_the_title(): void
    {
        $mailer = new class
        {
            use EmailTemplateTrait;

            public function format(string $text, bool $escape): string
            {
                return $this->textVariableFormat(value: $text, userName: '<img src=x onerror=alert(1)>', orderId: '100', escapeValues: $escape);
            }
        };

        $body = $mailer->format('Hi {userName}, order {orderId}', true);
        $this->assertSame('Hi &lt;img src=x onerror=alert(1)&gt;, order 100', $body);
        $this->assertStringContainsString('&lt;img', Blade::render('{!! $body !!}', ['body' => $body]));

        $title = $mailer->format('Hi {userName}', false);
        $this->assertStringContainsString('<img', $title);
        $this->assertStringContainsString('&lt;img', Blade::render('{{ $title }}', ['title' => $title]));
    }
}
