<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Base completion object class
 *
 * @package    block_exaaichat
 * @copyright  2025 GTN Solutions https://gtn-solutions.com
 * @copyright  based on work by Limekiller https://github.com/Limekiller/moodle-block_openai_chat
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_exaaichat\completion;

use block_exaaichat\callback_helper;
use block_exaaichat\helper;
use block_exaaichat\locallib;
use block_exaaichat\logger;

defined('MOODLE_INTERNAL') || die;

abstract class completion_base {

    protected string $apikey = '';

    protected string $assistantname = '';
    protected string $username = '';

    // protected string $prompt = '';
    protected string $sourceoftruth;
    protected string $model;
    protected float $temperature;
    protected int $max_output_tokens;
    protected float $topp;
    protected $frequency;
    protected $presence;

    protected string $assistant;
    protected string $instructions = '';
    protected string $endpoint = '';
    protected array $vector_store_ids = [];
    protected string $log_id = '';
    protected bool $tool_calling_enabled = true;

    /**
     * Initialize all the class properties that we'll need regardless of model
     * @param object $config the block config
     * @param string $message The most recent message sent by the user
     * @param string $thread_id conversion thread_id
     * @param array $history An array of objects containing the history of the conversation (eg. for stateless Chat API)
     * @throws \coding_exception
     * @throws \dml_exception
     */
    public function __construct(object $config, protected string $message, protected string $thread_id = '', protected array $history = [], protected string $page_content = '') {
        $config = clone $config;

        // Stable id for grouping all debug log lines of this turn. Unlike $thread_id (which
        // the responses API reassigns mid-call), this is set once and never changed. The
        // "new:" prefix marks a freshly started conversation (no incoming thread_id).
        $this->log_id = $thread_id ?: ('localid:' . random_string(12));

        if (!get_config('block_exaaichat', 'allowinstancesettings')) {
            $global_configs_to_use = [
                'api_type',
                'apikey',

                // 'instructions',
                // 'sourceoftruth',

                // 'persistconvo',
                'assistantname',
                'model',
                'endpoint',
                'temperature',
                'topp',
                'vector_store_ids',
                // 'prompt',
                'max_output_tokens',
                // Keep the legacy setting available until existing installations migrate.
                'maxlength',
                'frequency',
                'presence',
            ];

            foreach ($global_configs_to_use as $cfgname) {
                if (!in_array($cfgname, $config->settings_to_keep ?? [])) {
                    unset($config->{$cfgname});
                }
            }
        }

        $current_api_type = preg_replace('!^.*\\\\!', '', static::class);
        $this->apikey = locallib::resolve_apikey($config, $current_api_type);

        // Only fall back to global settings if not explicitly set (null).
        $this->instructions = isset($config->instructions) ? trim($config->instructions) : $this->get_plugin_setting('instructions', '');
        $this->sourceoftruth = isset($config->sourceoftruth) ? trim($config->sourceoftruth) : $this->get_plugin_setting('sourceoftruth', '');

        // $this->persistconvo = $config->persistconvo ?? $this->get_plugin_setting( 'persistconvo', 0);
        $this->username = $config->username ?? '' ?: $this->get_plugin_setting('username', get_string('defaultusername', 'block_exaaichat'));
        $this->assistantname = $config->assistantname ?? '' ?: $this->get_plugin_setting('assistantname', get_string('defaultassistantname', 'block_exaaichat'));;

        // falls model "other" gewählt wurde, dann den Wert aus dem Eingabefeld model_other verwenden
        if (($config->model ?? '') === 'other') {
            $config->model = $config->model_other ?? '';
        }
        $this->model = $config->model ?? '' ?: locallib::get_default_model();
        // bei komma-getrennten Modellen das erste als Default verwenden
        $this->model = explode(',', $this->model)[0];

        $this->endpoint = $config->endpoint ?? '';
        $this->temperature = $config->temperature ?? $this->get_plugin_setting('temperature', 0.5);;
        $this->topp = $config->topp ?? $this->get_plugin_setting('topp', 1);

        $vector_store_ids = trim($config->vector_store_ids ?? '');
        if ($vector_store_ids) {
            $this->vector_store_ids = preg_split('![\s,]+!', $vector_store_ids);
        }
        // The vector store managed from the uploaded block documents (file_search).
        if ($config->managed_vector_store_id ?? '') {
            $this->vector_store_ids[] = $config->managed_vector_store_id;
        }

        // $this->prompt = $config->prompt ?? $this->get_plugin_setting('prompt', get_string('defaultprompt', 'block_exaaichat'));

        $this->max_output_tokens = max(1, (int)($config->max_output_tokens
            // Read the legacy block setting for existing block instances.
            ?? $config->maxlength
            ?? $this->get_plugin_setting('max_output_tokens',
                // Read the legacy global setting for existing installations.
                $this->get_plugin_setting('maxlength', 1500))));
        $this->frequency = $config->frequency ?? $this->get_plugin_setting('frequency', 1);
        $this->presence = $config->presence ?? $this->get_plugin_setting('presence', 1);
        // The site setting is a master switch, so admins can prevent any block from exposing Moodle data to the AI.
        // Existing blocks without the block setting keep tool calling enabled.
        $this->tool_calling_enabled = get_config('block_exaaichat', 'tool_calling_enabled')
            && ($config->tool_calling_enabled ?? true);

        $this->init($config);
    }

    protected function init(object $config) {
        // can be overridden by child classes
    }

    /**
     * Get the block_exaaichat config for a given course.
     * Returns the block instance config if found, otherwise an empty object.
     */
    public static function get_course_config(int $courseid): ?object {
        global $DB;

        $block_record = $DB->get_record('block_instances', [
            'blockname' => 'exaaichat',
            'parentcontextid' => \context_course::instance($courseid)->id,
        ]);

        if ($block_record) {
            $block = block_instance($block_record->blockname, $block_record);
            return $block->config ?? null;
        }

        return null;
    }

    public static function create_from_config(object $config, string $message, string $thread_id = '', array $history = [], string $page_content = ''): static {
        // A provider selected in the chat (settings_to_keep) brings its own api_type, also without instance settings.
        if (get_config('block_exaaichat', 'allowinstancesettings') || in_array('api_type', $config->settings_to_keep ?? [])) {
            $api_type = $config->api_type ?? '';
        } else {
            $api_type = '';
        }
        $api_type = $api_type ?: locallib::get_api_type();
        $engine_class = "\block_exaaichat\completion\\{$api_type}";

        return new $engine_class($config, $message, $thread_id, $history, $page_content);
    }

    public static function create_from_type(string $api_type): ?static {
        $engine_class = "\block_exaaichat\completion\\{$api_type}";

        if (!class_exists($engine_class)) {
            return null;
        }

        return new $engine_class((object)[], '');
    }

    public abstract function create_completion(): array;

    /**
     * Callers that use the AI for a single fixed task (like generating a report) can turn off tool calling,
     * so the model can't pull in extra data.
     */
    public function set_tool_calling_enabled(bool $enabled): static {
        $this->tool_calling_enabled = $enabled;
        return $this;
    }

    public function set_max_output_tokens(int $maxoutputtokens): static {
        $this->max_output_tokens = max(1, $maxoutputtokens);
        return $this;
    }

    /**
     * Attempt to get the saved value for a setting; if this isn't set, return a passed default instead
     * @param string $settingname The name of the setting to fetch
     * @param mixed $default_value default_value: The default value to return if the setting isn't already set
     * @return mixed The saved or default value
     */
    protected function get_plugin_setting(string $settingname, mixed $default_value = null): mixed {
        $setting = get_config('block_exaaichat', $settingname);
        if (!$setting && $setting != 0) {
            $setting = $default_value;
        }
        return $setting;
    }

    protected function get_sourceoftruth(): string {
        // TOOD: die logik hier überdenken
        /*
        $sourceoftruth = get_config('block_exaaichat', 'sourceoftruth');

        if ($sourceoftruth || $this->sourceoftruth) {
            $sourceoftruth =
                get_string('sourceoftruthpreamble', 'block_exaaichat')
                . $sourceoftruth . "\n\n"
                . $this->sourceoftruth . "\n\n";
        } else {
            $sourceoftruth = '';
        }

        $sourceoftruth = trim($sourceoftruth); //  . ' ' . $this->prompt);
        */
        $sourceoftruth = helper::generate_placeholders($this->sourceoftruth);
        if ($sourceoftruth) {
            $sourceoftruth = get_string('sourceoftruthpreamble', 'block_exaaichat') . $sourceoftruth;
        }

        return $sourceoftruth;
    }

    protected function get_instructions(): string {
        return $this->instructions;
    }

    /**
     *
     * add debug output to the logger
     * @param mixed ...$args
     * @return void
     */
    protected function debug(...$args): void {
        logger::debug_grouped($this->log_id, ...$args);
    }

    /**
     * add error output to the logger and throw an exception
     * @param mixed ...$args
     * @throws \moodle_exception
     */
    protected function throw(...$args): void {
        $this->debug($args);
        throw new \moodle_exception(json_encode($args));
    }

    /**
     * Execute an AI tool call, logging it grouped under the current thread.
     */
    protected function call_tool(object $function): string {
        return callback_helper::call_tool($function, $this->log_id);
    }

    /**
     * Whether this provider supports OpenAI vector stores / file_search. Overridden by providers
     * that do.
     */
    public function supports_vector_store(): bool {
        return false;
    }

    public function get_models(): array {
        return [
            'gpt-5.6' => 'gpt-5.6',
            'gpt-5.6-sol' => 'gpt-5.6-sol',
            'gpt-5.6-terra' => 'gpt-5.6-terra',
            'gpt-5.6-luna' => 'gpt-5.6-luna',
            'gpt-5.5' => 'gpt-5.5',
            'gpt-5.4' => 'gpt-5.4',
            'gpt-5.4-mini' => 'gpt-5.4-mini',
            'gpt-5.4-nano' => 'gpt-5.4-nano',
            'gpt-5.2' => 'gpt-5.2',
            'gpt-5.1' => 'gpt-5.1',
            'gpt-5' => 'gpt-5',
            'gpt-5-mini' => 'gpt-5-mini',
            'gpt-5-nano' => 'gpt-5-nano',
            'gpt-4.1' => 'gpt-4.1',
            'gpt-4.1-mini' => 'gpt-4.1-mini',
            'gpt-4.1-nano' => 'gpt-4.1-nano',
            'gpt-4o' => 'gpt-4o',
            'gpt-4o-2024-11-20' => 'gpt-4o-2024-11-20',
            'gpt-4o-2024-08-06' => 'gpt-4o-2024-08-06',
            'gpt-4o-2024-05-13' => 'gpt-4o-2024-05-13',
            'gpt-4o-mini-2024-07-18' => 'gpt-4o-mini-2024-07-18',
            'gpt-4o-mini' => 'gpt-4o-mini',
            'gpt-4-turbo-preview' => 'gpt-4-turbo-preview',
            'gpt-4-turbo-2024-04-09' => 'gpt-4-turbo-2024-04-09',
            'gpt-4-turbo' => 'gpt-4-turbo',
            'gpt-4-32k-0314' => 'gpt-4-32k-0314',
            'gpt-4-1106-preview' => 'gpt-4-1106-preview',
            'gpt-4-0613' => 'gpt-4-0613',
            'gpt-4-0314' => 'gpt-4-0314',
            'gpt-4-0125-preview' => 'gpt-4-0125-preview',
            'gpt-4' => 'gpt-4',
            'gpt-3.5-turbo-16k-0613' => 'gpt-3.5-turbo-16k-0613',
            'gpt-3.5-turbo-16k' => 'gpt-3.5-turbo-16k',
            'gpt-3.5-turbo-1106' => 'gpt-3.5-turbo-1106',
            'gpt-3.5-turbo-0125' => 'gpt-3.5-turbo-0125',
            'gpt-3.5-turbo' => 'gpt-3.5-turbo',
        ];
    }

    public static function model_supports_tool_calling(string $model): bool {
        $model = strtolower($model);

        $supported_prefixes = [
            // OpenAI
            'gpt-',
            // Gemini
            'gemini-',
            // Meta Llama
            'llama',
            // Mistral
            'mistral',
            // Alibaba Qwen
            'qwen',
            // DeepSeek (v3/chat support tools, r1 doesn't)
            'deepseek-v',
            'deepseek-chat',
            // IBM Granite
            'granite',
            // Microsoft Phi
            'phi',
            // Cohere Command
            'command-r',
            // Nvidia Nemotron
            'nemotron',
            // Others
            'cogito',
            'kimi-k2',
            'glm-',
            'minimax',
            'gpt-oss',
            'firefunction',
            'hermes',
        ];

        foreach ($supported_prefixes as $prefix) {
            if (str_starts_with($model, $prefix)) {
                return true;
            }
        }

        return false;
    }

    protected function curl_pre_check(string $endpoint): ?array {
        $curl = new \curl();
        $security = $curl->get_security();

        // check if request will be blocked before the actual post request
        if ($security->url_is_blocked($endpoint)) {
            // Parse URL to get host and port for detailed error message.
            $url = new \moodle_url($endpoint);
            $host = $url->get_host();
            $port = $url->get_port();
            $scheme = $url->get_scheme();
            if (!$port) {
                $port = ($scheme === 'https') ? 443 : 80;
            }

            // Build detailed error message by checking each setting using reflection.
            $errors = [get_string('error:request_blocked', 'block_exaaichat')];

            // Use reflection to call protected methods.
            $reflection = new \ReflectionClass($security);

            // Check if host is blocked.
            $hostMethod = $reflection->getMethod('host_is_blocked');
            $hostMethod->setAccessible(true);
            if ($hostMethod->invoke($security, $host)) {
                $errors[] = get_string('error:host_blocked', 'block_exaaichat', (object)['host' => $host]);
            }

            // Check if port is blocked.
            $portMethod = $reflection->getMethod('port_is_blocked');
            $portMethod->setAccessible(true);
            if ($portMethod->invoke($security, $port)) {
                $errors[] = get_string('error:port_not_allowed', 'block_exaaichat', (object)['port' => $port]);
            }

            return [
                'id' => 'error',
                "error" => implode(' ', $errors),
            ];
        }

        return null;
    }
}
