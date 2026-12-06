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
 * @package    block_exaaichat
 * @copyright  2025 GTN Solutions https://gtn-solutions.com
 * @copyright  based on work by Limekiller https://github.com/Limekiller/moodle-block_openai_chat
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace block_exaaichat;

use core_ai\aiactions\generate_text;

defined('MOODLE_INTERNAL') || die;

class locallib {
    /**
     * Fetch the current API type from the database, defaulting to "chat"
     * @return String: the API type (chat|azure|assistant)
     */
    public static function get_api_type() {
        $stored_type = get_config('block_exaaichat', 'api_type');
        if ($stored_type) {
            return $stored_type;
        }

        return 'chat';
    }

    /**
     * The selectable provider / API types. Callers prepend their own leading empty option as needed.
     */
    public static function get_api_types(): array {
        return [
            'ollama' => get_string('type_ollama', 'block_exaaichat'),
            'gemini' => get_string('type_gemini', 'block_exaaichat'),
            'chat' => get_string('type_chat', 'block_exaaichat'),
            'assistant' => get_string('type_assistant', 'block_exaaichat'),
            'responses' => get_string('type_responses', 'block_exaaichat'),
            'azure' => get_string('type_azure', 'block_exaaichat'),
        ];
    }

    public static function get_default_model(): string {
        $model = get_config('block_exaaichat', 'model');
        if ($model == 'other') {
            $model = get_config('block_exaaichat', 'model_other');
        }
        if (!$model) {
            $model = 'chat';
        }

        return $model;
    }

    public static function get_openai_api_url(): string {
        return get_config('block_exaaichat', 'openai_api_url') ?: 'https://api.openai.com/v1';
    }

    /**
     * Whether two api types share the same API key. chat/responses/assistant all talk to the same
     * OpenAI account, so a key configured for one is valid for the others. azure/gemini/ollama each
     * need their own key, so they only match themselves.
     */
    private static function same_key_family(string $a, string $b): bool {
        $openai = ['chat', 'responses', 'assistant'];
        if (in_array($a, $openai) && in_array($b, $openai)) {
            return true;
        }
        return $a === $b;
    }

    /**
     * Resolve the OpenAI api key for a block. Shared by the completion classes and the document sync
     * so both behave identically. The block's own key always wins; otherwise the site-wide key is
     * reused only when the block targets the same provider family as the site default (so the same
     * key is valid) and the block has no custom endpoint / is not a moodle AI provider.
     *
     * @param object $config the block instance config
     * @param string $api_type the provider the block is actually using (e.g. 'responses')
     */
    public static function resolve_apikey(object $config, string $api_type): string {
        // The block's own key always wins.
        if ($config->apikey ?? '') {
            return $config->apikey;
        }

        // A custom endpoint or a moodle AI provider points somewhere other than the site default, so
        // the site key does not apply.
        if (($config->is_moodle_ai_provider ?? false) || ($config->endpoint ?? '')) {
            return '';
        }

        // Otherwise reuse the site key only when it belongs to the same provider family.
        if (static::same_key_family($api_type, static::get_api_type())) {
            return (string)get_config('block_exaaichat', 'apikey');
        }

        return '';
    }

    /**
     * Return a list of available models
     * @return array The list of model info
     */
    public static function get_models(): array {
        $configmodels = trim(get_config('block_exaaichat', 'models'));
        if (!$configmodels) {
            return static::get_default_models();
        }

        $configmodels = array_filter(array_map('trim', explode("\n", $configmodels)));
        return array_combine($configmodels, $configmodels);
    }

    public static function clean_log(): void {
        global $DB;

        if (!$days = get_config('block_exaaichat', 'logging_retention_period')) {
            return;
        }

        $DB->execute('DELETE FROM {block_exaaichat_log} WHERE timecreated < ?', [time() - ($days * 24 * 60 * 60)]);
    }

    public static function get_moodle_ai_providers(): array {
        global $CFG;

        $ais = [];

        if (version_compare($CFG->release, '5.0', '>=')) {
            $providers = \core\di::get(\core_ai\manager::class)->get_sorted_providers();

            foreach ($providers as $provider) {
                if (!$provider->enabled) {
                    continue;
                }

                // AWS Bedrock is only reachable through the AWS SDK (signed requests), not an OpenAI compatible api.
                if ($provider instanceof \aiprovider_awsbedrock\provider) {
                    continue;
                }

                $actionconfig = $provider->actionconfig['core_ai\aiactions\generate_text'] ?? null;
                if (!$actionconfig || !$actionconfig['enabled']) {
                    continue;
                }

                $settings = $actionconfig['settings'] ?? [];
                if ($provider instanceof \aiprovider_azureai\provider) {
                    // Azure has no model, the deployment decides it. Build the same url as the Azure provider,
                    // the azure completion sends the api-key header Azure needs.
                    $api_type = 'azure';
                    $model = $settings['deployment'] ?? '';
                    $endpoint = rtrim($provider->config['endpoint'] ?? '', '/') . '/openai/deployments/' . $model .
                        '/chat/completions?api-version=' . ($settings['apiversion'] ?? '');
                } else {
                    // DeepSeek and Gemini have an OpenAI compatible api, so they use the chat completion.
                    $api_type = $provider instanceof \aiprovider_ollama\provider ? 'ollama' : 'chat';
                    $model = $settings['model'] ?? '';
                    // Ollama has the endpoint in the provider config.
                    $endpoint = ($settings['endpoint'] ?? '') ?: ($provider->config['endpoint'] ?? '');
                }

                $ais[] = (object)[
                    'id' => $provider->id,
                    'name' => $provider->name,
                    'apikey' => ($provider->config['apikey'] ?? '') ?: ($provider->config['password'] /* for ollama */ ?? ''),
                    'api_type' => $api_type,
                    // globalratelimit
                    // userratelimit
                    'model' => $model,
                    'endpoint' => $endpoint,
                    'modelsettings' => $actionconfig['modelsettings'][$actionconfig['model'] ?? ''] ?? [],
                ];
            }

            return $ais;
        } elseif (version_compare($CFG->release, '4.5', '>=')) {
            $providers = current(\core_ai\manager::get_providers_for_actions([generate_text::class], true));
            $action = new generate_text(1, 1, '');
            foreach ($providers as $provider) {
                /* @var \core_ai\provider $provider */
                $classname = 'process_' . $action->get_basename();
                $classpath = substr($provider::class, 0, strpos($provider::class, '\\') + 1);
                $processclass = $classpath . $classname;
                if (!class_exists($processclass)) {
                    continue;
                }
                $processor = new $processclass($provider, $action);

                $call_private_method = function($instance, $methodName) {
                    $method = new \ReflectionMethod($instance, $methodName);
                    $method->setAccessible(true); // allow access
                    return $method->invoke($instance);
                };

                $get_private_property = function($instance, $propertyName) {
                    $property = new \ReflectionProperty($instance, $propertyName);
                    $property->setAccessible(true); // allow access
                    return $property->getValue($instance);
                };

                // The processor methods are private and differ per provider, so a provider that doesn't
                // have them (e.g. a third-party one) is skipped instead of breaking every page with the chat.
                try {
                    $endpoint = (string)$call_private_method($processor, 'get_endpoint');

                    if (method_exists($processor, 'get_deployment_name')) {
                        // Azure has no model, the deployment decides it. Its endpoint already contains the
                        // deployment and api version, and the azure completion sends the api-key header Azure needs.
                        $model = $call_private_method($processor, 'get_deployment_name');
                        $api_type = 'azure';
                    } else {
                        $model = $call_private_method($processor, 'get_model');
                        $api_type = 'chat';
                    }

                    $apikey = $get_private_property($provider, 'apikey');
                } catch (\Throwable $e) {
                    continue;
                }

                if (!$model && preg_match('!^https://generativelanguage.googleapis.com/v1beta/models/([^/:]+)!', $endpoint, $matches)) {
                    // For Gemini model is inside the url
                    $model = $matches[1];
                }

                $ais[] = (object)[
                    'id' => 'provider-' . $provider->get_name(),
                    'name' => $model ?: ucfirst(str_replace('aiprovider_', '', $provider->get_name())),
                    'apikey' => $apikey,
                    'api_type' => $api_type,
                    // globalratelimit
                    // userratelimit
                    'model' => $model,
                    'endpoint' => $endpoint,
                    'modelsettings' => [],
                ];
            }
        }

        return $ais;
    }

    public static function get_placeholders(): array {
        $placeholders = [];
        $placeholders[] = [
            'placeholder' => get_string('placeholders:user.fullname:placeholder', 'block_exaaichat', '{user.fullname}'),
            'label' => get_string('placeholders:user.fullname:name', 'block_exaaichat'),
        ];
        $placeholders[] = [
            'placeholder' => get_string('placeholders:userdate:placeholder', 'block_exaaichat', '{userdate}'),
            'label' => get_string('placeholders:userdate:name', 'block_exaaichat'),
        ];

        return $placeholders;
    }

    public static function get_placeholders_gradebook_additional(): array {
        $placeholders = [];

        // New syntax examples for course total.
        $placeholders[] = [
            'placeholder' => get_string('placeholders:grade:coursetotal:placeholder', 'block_exaaichat', '{grade:coursetotal}'),
            'label' => get_string('placeholders:grade:coursetotal:name', 'block_exaaichat'),
        ];
        $placeholders[] = [
            'placeholder' => get_string('placeholders:range:coursetotal:placeholder', 'block_exaaichat', '{range:coursetotal}'),
            'label' => get_string('placeholders:range:coursetotal:name', 'block_exaaichat'),
        ];

        return $placeholders;
    }
}
