<?php

/**
 * Class Rss_Form_Feed
 */
class Rss_Form_Feed extends Siberian_Form_Abstract
{

    /**
     * @throws Zend_Form_Exception
     */
    public function init()
    {
        parent::init();

        $this
            ->setAction(__path("/rss/application/edit-post"))
            ->setAttrib("id", "form-rss");

        /** Bind as a create form */
        self::addClass("create", $this);

        $this->addSimpleHidden("feed_id");

        $title = $this->addSimpleText("title", p__("rss","Title"));
        $title
            ->setRequired(true);

        $this->addSimpleCheckbox("replace_title", p__("rss","Replace feed title"));

        $subtitle = $this->addSimpleTextarea("subtitle", p__("rss","Description / Subtitle"));

        $this->addSimpleCheckbox("replace_subtitle", p__("rss","Replace feed subtitle"));

        $link = $this->addSimpleText("link", p__("rss","Feed URL (RSS)"));
        $link
            ->setRequired(true);

        $thumbnailTitle = p__("rss", "Add a thumbnail");
        $this->addSimpleImage("thumbnail", $thumbnailTitle, $thumbnailTitle, [
            "width" => 256,
            "height" => 256,
        ]);

        $this->addSimpleCheckbox("replace_thumbnail", p__("rss","Replace feed thumbnail"));

        $value_id = $this->addSimpleHidden("value_id");
        $value_id
            ->setRequired(true);

        $submit = $this->addSubmit(p__("rss", "Save"), p__("rss", "Save"));
        $submit->addClass("pull-right");
    }

    /**
     * The server is about to fetch this URL itself (the "link" field, tested right after this call, then
     * fetched again on every mobile client view): reject it here, at save time, with a normal validation
     * error, if it resolves to a private or internal address. See \Siberian\Net\SafeUrl for why the resolved
     * address is what counts, never the text that was typed.
     *
     * @param array $data
     * @return bool
     */
    public function isValid($data)
    {
        $valid = parent::isValid($data);

        if ($valid && isset($data["link"])) {
            try {
                \Siberian\Net\SafeUrl::assertSafeForServerFetch($data["link"]);
            } catch (\Exception $e) {
                $this->getElement("link")->addError($e->getMessage());
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * @param $feedId
     */
    public function setFeedId($feedId)
    {
        $this
            ->getElement("feed_id")
            ->setValue($feedId)
            ->setRequired(true);
    }
}