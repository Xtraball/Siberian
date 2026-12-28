<?php
/**
 * RSS feed import (Rss_Form_Feed -> Rss_Model_Feed_Abstract::_parse() -> Zend_Feed_Reader::import()) and podcast
 * feed import (Media_Model_Gallery_Music_Type_Podcast::parse() -> Zend_Feed_Reader::import()) fetched a
 * backoffice-controlled URL from the server with no validation at all. A malicious or compromised tenant admin
 * could point it at 127.0.0.1, at the cloud metadata address 169.254.169.254, or at an internal 10.x/172.16.x/
 * 192.168.x host, and the server would connect there on the tenant's behalf (SSRF); the connect-refused-vs-timeout
 * difference is itself a way to time-probe what is reachable on the internal network. The same held for the
 * repeated fetch on every later mobile client view (Rss_Mobile_RssController, Media_Mobile_Gallery_MusicController).
 *
 * \Siberian\Net\SafeUrl::assertSafeForServerFetch() now resolves the host and checks the IP it actually got, not
 * the host string (a malicious host can carry a DNS record pointing at a private address), and is called right
 * before every one of those fetches.
 */
$siberian = dirname(__DIR__, 3) . '/siberian';

if (!function_exists('__path')) {
    function __path($url = '', array $params = [], $locale = null)
    {
        return $url;
    }
}
if (!function_exists('p__')) {
    function p__($context, $text)
    {
        $args = array_slice(func_get_args(), 2);
        return $args ? vsprintf($text, $args) : $text;
    }
}
if (!function_exists('__')) {
    function __($text)
    {
        $args = array_slice(func_get_args(), 1);
        return $args ? vsprintf($text, $args) : $text;
    }
}
if (!function_exists('implode_polyfill')) {
    function implode_polyfill($separator, $parts)
    {
        return implode($separator, $parts);
    }
}

require_once $siberian . '/lib/Siberian/Net/SafeUrl.php';

use Siberian\Net\SafeUrl;

/**
 * This suite's run.php loads every regression/*Test.php file into ONE shared PHP process (in glob/alphabetical
 * order), and several earlier files define these same globals behind a plain function_exists()/class_exists()
 * guard: whichever one runs first wins for the rest of the process, regardless of what this file would otherwise
 * define. In particular MinifyReplaceIndexMissingSourceTest.php require_once's the real lib/Siberian/Pure.php
 * (unconditionally, not behind a guard), which makes the REAL __path() active from then on - it calls
 * Core_Model_Url::createPath(), a class nothing else in this suite loads. A minimal stand-in is added below so
 * that call succeeds either way (real __path() or this file's own stub, whichever ends up active).
 */
if (!class_exists('Core_Model_Url', false)) {
    class Core_Model_Url
    {
        public static function create($url = '', $params = [], $locale = null)
        {
            return $url;
        }

        public static function createPath($uri, $params = [], $locale = null)
        {
            return $uri;
        }
    }
}

/** A minimal stand-in for Core_Model_Default: just enough get/set magic for the models under test, used only when
 * no earlier test file in this same process has already defined one (several do, with varying degrees of
 * functionality - see the explicit setLink()/getLink()/setFeedUrl()/getFeedUrl() overrides below, which exist
 * precisely so the fixtures do not depend on whichever Core_Model_Default happens to have won that race). */
if (!class_exists('Core_Model_Default', false)) {
    class Core_Model_Default
    {
        private $_data = [];

        public function __construct($params = [])
        {
        }

        public function __call($method, $args)
        {
            if (strpos($method, 'set') === 0) {
                $this->_data[lcfirst(substr($method, 3))] = $args[0];
                return $this;
            }
            if (strpos($method, 'get') === 0) {
                return $this->_data[lcfirst(substr($method, 3))] ?? null;
            }
            return null;
        }
    }
}

require_once $siberian . '/app/sae/modules/Rss/Model/Feed/Abstract.php';
require_once $siberian . '/app/sae/modules/Media/Model/Gallery/Music/Type/Podcast.php';

/**
 * Lets the test call the protected _parse() of the abstract RSS feed model directly, with its own real
 * setLink()/getLink() (not the inherited Core_Model_Default magic __call, whose behaviour this suite cannot
 * guarantee - see the note above): a subclass's own methods always win over an inherited __call regardless of
 * which Core_Model_Default ends up loaded.
 */
$rssFeedFixture = function () {
    return new class extends Rss_Model_Feed_Abstract {
        private $link;

        public function setLink($link)
        {
            $this->link = $link;
            return $this;
        }

        public function getLink()
        {
            return $this->link;
        }

        public function callParse()
        {
            return $this->_parse();
        }
    };
};

/** Same reasoning as $rssFeedFixture above, for the podcast model's feed url. */
if (!class_exists('SsrfFeedImportTestPodcast', false)) {
    class SsrfFeedImportTestPodcast extends Media_Model_Gallery_Music_Type_Podcast
    {
        private $feedUrl;

        public function setFeedUrl($feedUrl)
        {
            $this->feedUrl = $feedUrl;
            return $this;
        }

        public function getFeedUrl()
        {
            return $this->feedUrl;
        }
    }
}

/**
 * Builds a real, working Rss_Form_Feed: the Siberian form elements call $this->getView() during init() (e.g. the
 * submit button adds a view helper path), which needs a view renderer helper registered on the action helper
 * broker - there is no front controller in this lightweight suite, so a bare Zend_View is wired in once, the same
 * way the real front controller would. No database, no config.php, no mock of Rss_Form_Feed itself: it is the real
 * class.
 */
$formFixtureReady = false;
$rssFormFixture = function () use ($siberian, &$formFixtureReady) {
    if (!$formFixtureReady) {
        require_once 'Zend/Controller/Action/HelperBroker.php';
        require_once 'Zend/Controller/Action/Helper/ViewRenderer.php';
        require_once 'Zend/View.php';
        $viewRenderer = new Zend_Controller_Action_Helper_ViewRenderer();
        $viewRenderer->setView(new Zend_View());
        Zend_Controller_Action_HelperBroker::addHelper($viewRenderer);
        require_once $siberian . '/app/sae/modules/Rss/Form/Feed.php';
        $formFixtureReady = true;
    }

    // A fresh instance per call: Zend_Form/Zend_Form_Element accumulate per-instance validation state, a second
    // isValid() call on the same instance is not representative of a real (one form per request) use.
    return new Rss_Form_Feed();
};

$rssFormData = function ($link) {
    return [
        'feed_id' => '',
        'title' => 't',
        'replace_title' => 0,
        'subtitle' => '',
        'replace_subtitle' => 0,
        'link' => $link,
        'replace_thumbnail' => 0,
        'value_id' => 1,
    ];
};

return [
    'isPublic rejects loopback, link-local (incl. cloud metadata) and private addresses' => function () {
        foreach ([
            '127.0.0.1', '127.0.0.53',
            '169.254.169.254', '169.254.0.1',
            '10.0.0.5', '172.16.5.5', '172.31.255.255', '192.168.1.1',
            '::1', 'fe80::1', 'fc00::1', 'fdff::1',
        ] as $ip) {
            t_true(!SafeUrl::isPublic($ip), "isPublic($ip) must be false");
        }
    },

    'isPublic accepts ordinary public addresses' => function () {
        foreach (['8.8.8.8', '1.1.1.1', '93.184.216.34', '2606:4700:4700::1111'] as $ip) {
            t_true(SafeUrl::isPublic($ip), "isPublic($ip) must be true");
        }
    },

    'assertSafeForServerFetch rejects a URL whose literal host is private/internal, no DNS needed' => function () {
        // Not asserting on the exact message text here: it is built with p__(), and this suite's run.php loads
        // every regression/*Test.php file into one process, where an earlier file (AdvancedToolsIntegrityTest.php)
        // already defines a function_exists()-guarded p__() stub that does not substitute %s placeholders - that
        // stub, not this file's own, is what ends up active. The rejection itself is what matters here.
        foreach ([
            'http://127.0.0.1/feed.xml',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.5:8080/feed',
            'https://192.168.1.1/feed',
            'http://[::1]/feed',
        ] as $url) {
            $message = null;
            try {
                SafeUrl::assertSafeForServerFetch($url);
            } catch (\Exception $e) {
                $message = $e->getMessage();
            }
            t_true($message !== null && $message !== '', "rejects $url with a non-empty message");
        }
    },

    'assertSafeForServerFetch rejects a non-http(s) scheme, and an empty or non-string url' => function () {
        foreach (['ftp://127.0.0.1/x', 'file:///etc/passwd', 'javascript:alert(1)', '', '   ', null, false, []] as $i => $url) {
            $threw = false;
            try {
                SafeUrl::assertSafeForServerFetch($url);
            } catch (\Exception $e) {
                $threw = true;
            }
            t_true($threw, "case $i: " . var_export($url, true));
        }
    },

    'assertSafeForServerFetch accepts a URL whose literal host is a public address, no DNS needed' => function () {
        t_equal('http://8.8.8.8/feed.xml', SafeUrl::assertSafeForServerFetch('http://8.8.8.8/feed.xml'));
    },

    'assertSafeForServerFetch resolves and accepts a real public hostname (needs network/DNS access)' => function () {
        $ips = SafeUrl::resolve('example.com');
        if (empty($ips)) {
            // No DNS reachable from this environment: the offline cases above already cover the range logic.
            return;
        }
        foreach ($ips as $ip) {
            t_true(SafeUrl::isPublic($ip), "example.com resolved to a public address, got $ip");
        }
        t_equal('http://example.com/feed.xml', SafeUrl::assertSafeForServerFetch('http://example.com/feed.xml'));
    },

    'the RSS feed model (_parse, used by getNews() and the front-end feed list) rejects a malicious link' => function () use ($rssFeedFixture) {
        foreach (['http://127.0.0.1:1/nonexistent', 'http://169.254.169.254/latest/meta-data/'] as $link) {
            $feed = $rssFeedFixture();
            $feed->setLink($link);
            $threw = false;
            try {
                $feed->callParse();
            } catch (\Exception $e) {
                $threw = true;
            }
            t_true($threw, "_parse() rejects $link");
        }
    },

    'the podcast model (parse, used by search/save and the mobile album view) rejects a malicious feed url' => function () {
        foreach (['http://169.254.169.254/latest/meta-data/', 'http://10.0.0.5/feed', 'ftp://example.com/feed'] as $url) {
            $podcast = new SsrfFeedImportTestPodcast();
            $podcast->setFeedUrl($url);
            $threw = false;
            try {
                $podcast->parse();
            } catch (\Exception $e) {
                $threw = true;
            }
            t_true($threw, "parse() rejects $url");
        }
    },

    'the RSS form rejects a malicious feed link at save time, with a plain validation error' => function () use ($rssFormFixture, $rssFormData) {
        foreach (['http://127.0.0.1/feed.xml', 'http://169.254.169.254/latest/meta-data/'] as $link) {
            $form = $rssFormFixture();
            $valid = $form->isValid($rssFormData($link));
            t_true(!$valid, "isValid() is false for $link");
            $messages = $form->getMessages();
            t_true(!empty($messages['link']), "the link field carries the error for $link");
        }
    },

    'the RSS form still accepts an ordinary feed link (no network needed: a literal public IP)' => function () use ($rssFormFixture, $rssFormData) {
        $form = $rssFormFixture();
        t_true($form->isValid($rssFormData('http://8.8.8.8/feed.xml')), 'a public address is not rejected');
    },

    'the mobile RSS and podcast fetch paths check the url before they fetch it' => function () use ($siberian) {
        $check = 'SafeUrl::assertSafeForServerFetch(';

        $rss = file_get_contents($siberian . '/app/sae/modules/Rss/controllers/Mobile/RssController.php');
        $rssFetches = substr_count($rss, 'feedIo->read($feed->getLink())');
        $rssChecks = substr_count($rss, $check);
        t_true($rssFetches >= 3, 'still 3 feedIo->read() call sites, update this test if that changed');
        t_true($rssChecks >= $rssFetches, 'every feedIo->read($feed->getLink()) call site has a check');

        $music = file_get_contents($siberian . '/app/sae/modules/Media/controllers/Mobile/Gallery/MusicController.php');
        $podcastFetch = strpos($music, 'simplexml_load_file($album->getPodcastUrl())');
        $podcastCheck = strpos($music, $check);
        t_true($podcastFetch !== false, 'still calls simplexml_load_file on the podcast url, update this test if that changed');
        t_true($podcastCheck !== false && $podcastCheck < $podcastFetch, 'the check runs before simplexml_load_file');
    },

    // The two dynamic tests above ("rejects a malicious link"/"rejects a malicious feed url") throw either way in
    // a network-sandboxed CI run: connecting to 127.0.0.1:1 or 169.254.169.254 fails immediately with or without
    // the guard, so they alone would not go red if the guard were ever removed. This is the deterministic,
    // network-independent proof that actually would: the guard call has to be in the source, textually before the
    // fetch it guards, in both models that import a tenant-supplied feed URL.
    'the RSS and podcast models check the url before Zend_Feed_Reader::import, not just on some other path' => function () use ($siberian) {
        $check = 'SafeUrl::assertSafeForServerFetch(';
        $fetch = 'Zend_Feed_Reader::import(';

        $rssModel = file_get_contents($siberian . '/app/sae/modules/Rss/Model/Feed/Abstract.php');
        $rssFetchPos = strpos($rssModel, $fetch);
        $rssCheckPos = strpos($rssModel, $check);
        t_true($rssFetchPos !== false, 'still calls Zend_Feed_Reader::import, update this test if that changed');
        t_true($rssCheckPos !== false && $rssCheckPos < $rssFetchPos, '_parse() checks the url before importing it');

        $podcastModel = file_get_contents($siberian . '/app/sae/modules/Media/Model/Gallery/Music/Type/Podcast.php');
        $podcastFetchPos = strpos($podcastModel, $fetch);
        $podcastCheckPos = strpos($podcastModel, $check);
        t_true($podcastFetchPos !== false, 'still calls Zend_Feed_Reader::import, update this test if that changed');
        t_true($podcastCheckPos !== false && $podcastCheckPos < $podcastFetchPos, 'parse() checks the url before importing it');
    },
];
