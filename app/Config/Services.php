<?php

namespace Config;

use App\Libraries\Ai_client_exception;
use App\Libraries\Ai_client_interface;
use App\Libraries\MY_Language;
use App\Libraries\Speech_to_text_interface;
use Locale;
use HTMLPurifier;
use HTMLPurifier_Config;
use CodeIgniter\Config\BaseService;
use Config\Services as AppServices;
use CodeIgniter\HTTP\IncomingRequest;

/**
 * Services Configuration file.
 *
 * Services are simply other classes/libraries that the system uses
 * to do its job. This is used by CodeIgniter to allow the core of the
 * framework to be swapped out easily without affecting the usage within
 * the rest of your application.
 *
 * This file holds any application-specific services, or service overrides
 * that you might need. An example has been included with the general
 * method format you should use for your service methods. For more examples,
 * see the core Services file at system/Config/Services.php.
 */
class Services extends BaseService
{
    /*
     * public static function example($getShared = true)
     * {
     *     if ($getShared) {
     *         return static::getSharedInstance('example');
     *     }
     *
     *     return new \CodeIgniter\Example();
     * }
     */

    /**
     * Responsible for loading the language string translations.
     *
     * @param string|null $locale
     * @param bool $getShared
     * @return MY_Language
     */
    public static function language(?string $locale = null, bool $getShared = true): MY_Language
    {
        if ($getShared) {
            return static::getSharedInstance('language', $locale)->setLocale($locale);
        }

        if (AppServices::get('request') instanceof IncomingRequest) {
            $requestLocale = AppServices::get('request')->getLocale();
        } else {
            $requestLocale = Locale::getDefault();
        }

        // Use '?:' for empty string check
        $locale = $locale ?: $requestLocale;

        return new MY_Language($locale);
    }

    /**
     * The model behind the sales agent. `fake` is the simulated one (staging and tests); anything
     * else is the real client. The class is resolved by name and checked: the implementations are
     * separate files, and an install that lacks one must fail with the agent's own exception, which
     * the controller already turns into "unavailable".
     *
     * Tests inject a double with Services::injectMock('sales_agent_ai_client', $double).
     *
     * @throws Ai_client_exception
     */
    public static function sales_agent_ai_client(bool $getShared = true): Ai_client_interface
    {
        if ($getShared) {
            return static::getSharedInstance('sales_agent_ai_client');
        }

        $driver = strtolower(trim((string) env('SALES_AGENT_AI_DRIVER', '')));
        $class  = $driver === 'fake' ? 'App\Libraries\Ai_client_fake' : 'App\Libraries\Ai_client_claude';

        if (! class_exists($class)) {
            throw new Ai_client_exception('The sales agent model client is not installed.');
        }

        return new $class();
    }

    /**
     * Speech to text for the sales agent, or null when voice is off: no driver configured, a driver
     * this install does not know, or one whose class is missing. Voice is optional, so none of those
     * is an error.
     */
    public static function sales_agent_speech_to_text(bool $getShared = true): ?Speech_to_text_interface
    {
        if ($getShared) {
            return static::getSharedInstance('sales_agent_speech_to_text');
        }

        $driver = strtolower(trim((string) env('SALES_AGENT_STT_DRIVER', '')));

        if ($driver !== 'fake') {
            return null;
        }

        $class = 'App\Libraries\Speech_to_text_fake';

        return class_exists($class) ? new $class() : null;
    }

    private static HTMLPurifier $htmlPurifier;

    public static function htmlPurifier($getShared = true): object
    {
        if ($getShared) {
            return static::getSharedInstance('htmlPurifier');
        }

        if (!isset(static::$htmlPurifier)) {
            $config = HTMLPurifier_Config::createDefault();
            static::$htmlPurifier = new HTMLPurifier($config);
        }

        return static::$htmlPurifier;
    }
}
