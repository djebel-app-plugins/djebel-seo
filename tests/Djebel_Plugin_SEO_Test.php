<?php

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

class Djebel_Plugin_SEO_Test extends TestCase
{
    private $original_options = [];
    private $hook_calls = [];
    private $hook_returns = null;

    protected function setUp(): void
    {
        $options_obj = Dj_App_Options::getInstance();
        $this->original_options = $options_obj->getAll();
    }

    protected function tearDown(): void
    {
        $options_obj = Dj_App_Options::getInstance();
        $options_obj->setData($this->original_options);
    }

    /**
     * The listener of the filter tests: it keeps what it was given and returns what the test put there.
     */
    public function recordHook($cur_val, $ctx = [])
    {
        $this->hook_calls[] = [ 'val' => $cur_val, 'ctx' => $ctx, ];

        return $this->hook_returns;
    }

    /**
     * Calls one method of the plugin with a listener on one filter.
     * @param array $params method, method_args (optional), filter, returns
     * @return Dj_App_Result success once the listener came off; output: what the method returned,
     *         hook_calls: what the listener was given, each call with its val and ctx
     */
    private function callWithFilter($params)
    {
        $res_obj = new Dj_App_Result();
        $seo_obj = Djebel_Plugin_SEO::getInstance();
        $method_args = empty($params['method_args']) ? [] : $params['method_args'];
        $this->hook_calls = [];
        $this->hook_returns = $params['returns'];
        Dj_App_Hooks::addFilter($params['filter'], [$this, 'recordHook']);

        try {
            $res_obj->output = call_user_func_array([$seo_obj, $params['method']], $method_args);
        } finally {
            $is_listener_removed = Dj_App_Hooks::removeFilter($params['filter'], [$this, 'recordHook']);
        }

        $res_obj->hook_calls = $this->hook_calls;
        $res_obj->status($is_listener_removed);

        return $res_obj;
    }

    /**
     * Pins the filter over one head tag's attributes: the listener gets the declared attributes as
     * an array, the tag is built from what it returns, an empty array drops the tag, and a wrong
     * answer keeps the declared ones. What the listener returns gets the same checks as config, so
     * it can't print an unsafe link or break out of an attribute.
     */
    public function testHeadTagAttribsCanBeFiltered()
    {
        $link_params = [ 'rel' => 'icon', 'href' => '/favicon.ico', ];

        $call_params = [
            'method' => 'renderHeadTag',
            'method_args' => [ $link_params, ],
            'filter' => 'app.plugin.seo.head_tag_attribs',
            'returns' => [ 'rel' => 'icon', 'type' => 'image/png', 'href' => '/моя.png', ],
        ];

        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame("<link rel=\"icon\" type=\"image/png\" href=\"/моя.png\" />\n", $call_res_obj->output);
        $this->assertSame($link_params, $call_res_obj->hook_calls[0]['val']);

        $call_params['returns'] = [];
        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertEmpty($call_res_obj->output, 'an empty array drops the tag');

        $wrong_answers = [ null, false, '<link rel="icon" href="/mine.ico" />', ];

        foreach ($wrong_answers as $wrong_answer) {
            $call_params['returns'] = $wrong_answer;
            $call_res_obj = $this->callWithFilter($call_params);
            $label = json_encode($wrong_answer);

            $this->assertTrue($call_res_obj->isSuccess(), $label);
            $this->assertSame("<link rel=\"icon\" href=\"/favicon.ico\" />\n", $call_res_obj->output, $label);
        }

        $call_params['returns'] = [ 'rel' => 'icon', 'href' => 'javascript:alert(1)', ];
        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertEmpty($call_res_obj->output, 'an unsafe link from a listener is never printed');

        $call_params['returns'] = [ 'rel' => 'icon', 'href' => '/a.ico', 'title' => '"><script>x</script>', ];
        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertStringNotContainsString('<script>', $call_res_obj->output);
        $this->assertStringContainsString('href="/a.ico"', $call_res_obj->output);
    }

    /**
     * Pins the filter over a formatted value: the listener gets what the format made with the value,
     * the format and the tags behind it, and an empty or wrong answer keeps the format's, since an
     * empty title would cost the page in search results. A value the format leaves alone, such as one
     * that already names the site, never reaches the listener.
     */
    public function testFormattedValueCanBeFiltered()
    {
        $tags = [ 'title' => 'Блог', 'site_title' => 'oterm', ];

        $call_params = [
            'method' => 'formatMetaValue',
            'method_args' => [ 'Блог', '{title} | {site_title}', $tags, ],
            'filter' => 'app.plugin.seo.formatted_value',
            'returns' => 'Новини | oterm',
        ];

        $call_res_obj = $this->callWithFilter($call_params);
        $hook_call = $call_res_obj->hook_calls[0];

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame('Новини | oterm', $call_res_obj->output);
        $this->assertSame('Блог | oterm', $hook_call['val']);
        $this->assertSame('Блог', $hook_call['ctx']['value']);
        $this->assertSame('{title} | {site_title}', $hook_call['ctx']['format']);
        $this->assertSame($tags, $hook_call['ctx']['tags']);

        $wrong_answers = [ null, '', [], false, ];

        foreach ($wrong_answers as $wrong_answer) {
            $call_params['returns'] = $wrong_answer;
            $call_res_obj = $this->callWithFilter($call_params);
            $label = json_encode($wrong_answer);

            $this->assertTrue($call_res_obj->isSuccess(), $label);
            $this->assertSame('Блог | oterm', $call_res_obj->output, $label);
        }

        $call_params['method_args'] = [ 'About oterm', '{title} | {site_title}', $tags, ];
        $call_params['returns'] = 'Mine';
        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame('About oterm', $call_res_obj->output);
        $this->assertEmpty($call_res_obj->hook_calls);
    }

    /**
     * Pins the filter over the merge tags: a tag the listener adds works in a configured format,
     * and a wrong answer formats as if nobody listened.
     */
    public function testFormatTagsCanBeFiltered()
    {
        $seo_obj = Djebel_Plugin_SEO::getInstance();
        $options_obj = Dj_App_Options::getInstance();
        $site_options = $options_obj->parseBuffer("[meta]\ndefault.title_format = \"{title} | {year}\"\n");
        $options_obj->setData($site_options);
        $fields = [ 'title' => 'Блог', ];
        $plain_fields = $seo_obj->formatMetaFields($fields);

        $call_params = [
            'method' => 'formatMetaFields',
            'method_args' => [ $fields, ],
            'filter' => 'app.plugin.seo.format_tags',
            'returns' => [ 'title' => 'Блог', 'year' => '2026', ],
        ];

        $call_res_obj = $this->callWithFilter($call_params);
        $hook_call = $call_res_obj->hook_calls[0];

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame([ 'title' => 'Блог | 2026', ], $call_res_obj->output);
        $this->assertSame('Блог', $hook_call['val']['title']);
        $this->assertSame($fields, $hook_call['ctx']['fields']);

        $call_params['returns'] = null;
        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame($plain_fields, $call_res_obj->output);
    }

    /**
     * Pins the filter over the meta a content file declares: what the listener returns is the
     * page's meta, it sees the file's whole front matter, and a listener that forgets its return
     * leaves what the file declared. In a process of its own, since the plugin keeps what it
     * collected for the rest of the request.
     */
    #[RunInSeparateProcess]
    public function testContentMetaCanBeFiltered()
    {
        $seo_obj = Djebel_Plugin_SEO::getInstance();
        $page_html = "<html><head><title>Old</title></head><body></body></html>";
        $front_matter = [ 'meta_title' => 'From the file', 'title' => 'Страница', ];

        $call_params = [
            'method' => 'collectContentMeta',
            'method_args' => [ 'content', [ 'meta' => $front_matter, ], ],
            'filter' => 'app.plugin.seo.content_meta',
            'returns' => [ 'meta_title' => 'Моята', ],
        ];

        $call_res_obj = $this->callWithFilter($call_params);
        $hook_call = $call_res_obj->hook_calls[0];
        $page = $seo_obj->updateMeta($page_html);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame('content', $call_res_obj->output, 'the content passes through');
        $this->assertSame([ 'meta_title' => 'From the file', ], $hook_call['val']);
        $this->assertSame($front_matter, $hook_call['ctx']['meta']);
        $this->assertStringContainsString('<title>Моята</title>', $page);

        $front_matter['meta_title'] = 'Second file';
        $call_params['method_args'] = [ 'content', [ 'meta' => $front_matter, ], ];
        $call_params['returns'] = null;
        $call_res_obj = $this->callWithFilter($call_params);
        $page = $seo_obj->updateMeta($page_html);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertStringContainsString('<title>Second file</title>', $page);
    }

    /**
     * Pins the filter over the page's display title, which a theme prints as its main heading: the
     * listener's text is the title, an empty one leaves the page without, and anything but text
     * keeps the file's own. In a process of its own, since the plugin keeps the title for the rest
     * of the request.
     */
    #[RunInSeparateProcess]
    public function testContentTitleCanBeFiltered()
    {
        $seo_obj = Djebel_Plugin_SEO::getInstance();
        $content_ctx = [ 'meta' => [ 'title' => 'Моята страница', ], ];
        $seo_obj->collectContentMeta('content', $content_ctx);

        $call_params = [
            'method' => 'getContentTitle',
            'filter' => 'app.plugin.seo.content_title',
            'returns' => 'Друга',
        ];

        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame('Друга', $call_res_obj->output);
        $this->assertSame('Моята страница', $call_res_obj->hook_calls[0]['val']);

        $call_params['returns'] = '';
        $call_res_obj = $this->callWithFilter($call_params);

        $this->assertTrue($call_res_obj->isSuccess());
        $this->assertSame('', $call_res_obj->output, 'an empty title leaves the page without');

        $wrong_answers = [ null, [], ];

        foreach ($wrong_answers as $wrong_answer) {
            $call_params['returns'] = $wrong_answer;
            $call_res_obj = $this->callWithFilter($call_params);
            $label = json_encode($wrong_answer);

            $this->assertTrue($call_res_obj->isSuccess(), $label);
            $this->assertSame('Моята страница', $call_res_obj->output, $label);
        }
    }
}
