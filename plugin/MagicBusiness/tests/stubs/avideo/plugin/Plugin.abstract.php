<?php
/**
 * TEST STUB of AVideo's plugin/Plugin.abstract.php (+ PluginTags, PluginDependency from
 * objects/plugin.php and ApiObject from plugin/API/API.php), reduced to what MagicBusiness uses.
 *
 * It lets unit tests load MagicBusiness.php without a running AVideo. It must not drift from
 * the real thing: tests/Unit/AvideoContractTest.php checks every assumption made here against the
 * real source files of the installed AVideo release.
 */
class PluginTags
{
    public static $FREE = ['success', 'Free', '', 'FREE'];
    public static $MONETIZATION = ['primary', 'Monetization', '', 'MONETIZATION'];
    public static $UNDERDEVELOPMENT = ['warning', 'Under Development', '', 'UNDERDEVELOPMENT'];
}

class PluginDependency
{
    public $pluginName;
    public $reason;
    public $required;

    public function __construct($pluginName, $reason = '', $required = true)
    {
        $this->pluginName = $pluginName;
        $this->reason = $reason;
        $this->required = $required;
    }
}

class ApiObject
{
    public $error;
    public $message;
    public $response;

    public function __construct($message = 'api not started or not found', $error = true, $response = [])
    {
        $this->message = $message;
        $this->error = $error;
        $this->response = $response;
    }
}

abstract class PluginAbstract
{
    /** @var array test hook: stored plugin config merged over getEmptyDataObject() */
    public static $testStoredData = [];

    abstract function getUUID();

    abstract function getName();

    abstract function getDescription();

    public function getPluginVersion()
    {
        return '1.0';
    }

    public function updateScript()
    {
        return true;
    }

    public function getTags()
    {
        return [];
    }

    public function getPluginDependencies()
    {
        return [];
    }

    public function getEmptyDataObject()
    {
        return new stdClass();
    }

    public function getDataObject()
    {
        return (object) array_merge((array) $this->getEmptyDataObject(), static::$testStoredData);
    }

    protected function addDataObjectHelper($property, $name, $description = '')
    {
    }

    public function getPluginMenu()
    {
        return '';
    }

    public function getHeadCode()
    {
        return '';
    }

    public function getFooterCode()
    {
        return '';
    }

    public function userCanWatchVideo($users_id, $videos_id)
    {
        return 0;
    }

    public function xsendfilePreVideoPlay()
    {
        return '';
    }

    public function userCanUpload($users_id)
    {
        return 0;
    }

    public function onUserSignup($users_id)
    {
        return null;
    }

    public function onEncoderNotifyIsDone($videos_id)
    {
        return false;
    }

    public function executeEveryMinute()
    {
    }
}
