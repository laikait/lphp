<?php

declare(strict_types=1);

final class WorkflowEffects
{
    public static function batch(array $input, Changes $changes, string $ns): array
    {
        $config = json_decode($changes->read('builder.json') ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        $key = $input['column'];
        $field = array_column($config['fields'] ?? [], null, 'name')[$key] ?? [];
        $states = array_map('trim', explode(',', $field['choices'] ?? ''));
        if (empty($config['crud']) || !preg_match('/^[a-z][a-z0-9_]*$/D', $config['table']) ||
            !preg_match('/^[A-Z][A-Za-z0-9]{0,55}Batch$/D', $input['job']) ||
            !in_array($field['widget'] ?? '', ['select','radio'], true) || !($field['editable'] ?? true) || !empty($field['writeRole']) ||
            $input['from'] === $input['to'] || !in_array($input['from'], $states, true) || !in_array($input['to'], $states, true)) {
            throw new InvalidArgumentException('Choose a class ending in Batch and two distinct states on an editable choice field.');
        }
        $cron = new \App\Engine\Scheduler\CronExpression(trim($input['cron']));
        $groups = $input['groups'] ?? [];
        $fields = array_column($config['fields'], null, 'name');
        if (!is_array($groups) || !array_is_list($groups) || count($groups) > 8) {
            throw new InvalidArgumentException('Use up to eight condition groups.');
        }
        foreach ($groups as $group) {
            if (!is_array($group) || !array_is_list($group) || !$group || count($group) > 8) {
                throw new InvalidArgumentException('Use one to eight conditions per group.');
            }
            foreach ($group as $test) {
                if (!is_array($test) || count($test) !== 3 || !array_is_list($test)
                    || !is_string($test[0]) || !isset($fields[$test[0]]) || !empty($fields[$test[0]]['readRole'])
                    || !in_array($test[1], ['=', '!=', '<', '>', '<=', '>='], true)
                    || !is_string($test[2]) || strlen($test[2]) > 256) {
                    throw new InvalidArgumentException('Check the workflow condition field, comparison and value.');
                }
            }
        }
        $tokens = ['{{groups}}' => var_export($groups, true), '{{retries}}' => !empty($input['retry']) ? '2' : '0',
            '{{class}}' => $input['job'],'{{ns}}' => $ns,'{{table}}' => var_export($config['table'], true),
            '{{event}}' => var_export('studio.' . $config['table'] . '.' . $input['job'], true),
            '{{timestamp}}' => !empty($config['timestamps']) ? ", 'updated_at' => gmdate('Y-m-d H:i:s')" : '',
            '{{filter}}' => !empty($config['soft']) ? "        \$matching = \$matching->whereNull('deleted_at');\n" : '',
            '{{limit}}' => (string) max(1, min(500, (int) $input['limit'])),
            '{{cron}}' => var_export((string) $cron, true),'{{zone}}' => "'UTC'"];
        foreach (['column','from','to'] as $key) {
            $tokens['{{' . $key . '}}'] = var_export($input[$key], true);
        }
        return ['module.php' => Source::append($changes->read('module.php'), strtr(file_get_contents(__DIR__ . '/schedule.stub'), $tokens)),
            'Jobs/' . $input['job'] . '.php' => strtr(file_get_contents(__DIR__ . '/batch.stub'), $tokens)];
    }

    public static function report(array $input, Changes $changes, string $ns): array
    {
        $config = json_decode($changes->read('builder.json') ?? '{}', true, 32, JSON_THROW_ON_ERROR);
        $job = $input['job'];
        $email = trim($input['email']);
        $table = $config['table'] ?? '';
        if (empty($config['crud']) || !preg_match('/^[a-z][a-z0-9_]{0,62}$/D', $table)
            || !preg_match('/^[A-Z][A-Za-z0-9]{0,55}Report$/D', $job)
            || ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL))) {
            throw new InvalidArgumentException('Choose a records module, a class ending in Report and an optional valid email.');
        }
        $cron = new \App\Engine\Scheduler\CronExpression(trim($input['cron']));
        if (!in_array($input['zone'], timezone_identifiers_list(), true)) {
            throw new InvalidArgumentException('Choose an IANA time zone such as Asia/Dhaka.');
        }
        $zone = new DateTimeZone($input['zone']);
        $key = $input['column'] ?? '';
        $filter = empty($config['soft']) ? '' : '        $query = $query->whereNull(\'deleted_at\');' . "\n";
        if ($key !== '') {
            if (!in_array($key, array_column($config['fields'], 'name'), true) || !is_string($input['value'])) {
                throw new InvalidArgumentException('Choose an existing column for the report.');
            }
            $filter .= '        $query = $query->where(' . var_export($key, true) . ', ' . var_export($input['value'], true) . ');' . "\n";
        }
        $tokens = ['{{class}}' => $job,'{{ns}}' => $ns,'{{table}}' => var_export($table, true),
            '{{event}}' => var_export("studio.$table.$job", true), '{{email}}' => var_export($email, true),
            '{{title}}' => var_export("$job totals", true),'{{filter}}' => $filter,
            '{{cron}}' => var_export((string) $cron, true),'{{zone}}' => var_export($zone->getName(), true)];
        $schedule = strtr(file_get_contents(__DIR__ . '/schedule.stub'), $tokens);
        return ['module.php' => Source::append($changes->read('module.php'), $schedule),
            "Jobs/$job.php" => strtr(file_get_contents(__DIR__ . '/report.stub'), $tokens)];
    }

    public static function tokens(array $rules): array
    {
        $hook = $email = $notice = $webhook = false;
        foreach ($rules as $rule) {
            $targets = $rule['destinations'] ?? [];
            $delay = $rule['webhookDelay'] ?? 0;
            if (!is_array($targets) || !array_is_list($targets) || count($targets) > 4
                || !is_int($delay) || $delay < 0 || $delay > 604800 || ($targets && empty($rule['webhook']))) {
                throw new InvalidArgumentException('Use a primary webhook, up to four additional destinations and a delay of at most a week.');
            }
            if (!empty($rule['webhook'])) {
                array_unshift($targets, $rule['webhook']);
            }
            if (count($targets) !== count(array_unique($targets))) {
                throw new InvalidArgumentException('Use each webhook destination once per rule.');
            }
            foreach ($targets as $url) {
                if (strlen($url) > 512 || !filter_var($url, FILTER_VALIDATE_URL) || !preg_match('~^https://[a-zA-Z0-9.-]+(?:/[a-zA-Z0-9_./%-]*)?$~D', $url)) {
                    throw new InvalidArgumentException('Use a public HTTPS webhook URL without credentials, query or fragment.');
                }
                $webhook = true;
            }
            if (($rule['hook'] ?? '') !== '') {
                if (!preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $rule['hook'])) {
                    throw new InvalidArgumentException('Choose a lowercase workflow event name.');
                }
                $hook = true;
            }
            if (($rule['recipient'] ?? '') !== '') {
                if (strlen($rule['recipient']) > 191 || trim($rule['subject'] ?? '') === '' || mb_strlen($rule['subject']) > 200) {
                    throw new InvalidArgumentException('Choose an inbox recipient ID and a title up to 200 characters.');
                }
                $notice = true;
            }
            if (($rule['email'] ?? '') !== '') {
                if (!filter_var($rule['email'], FILTER_VALIDATE_EMAIL) || !preg_match('/^[^\r\n]{1,160}$/D', $rule['subject'] ?? '')
                    || !is_numeric($rule['delay'] ?? 0) || (int) ($rule['delay'] ?? 0) < 0 || (int) ($rule['delay'] ?? 0) > 604800) {
                    throw new InvalidArgumentException('Choose a recipient, single-line subject and delay of up to one week.');
                }
                $email = true;
            }
        }
        $deps = $after = '';
        if ($webhook) {
            $deps .= '        private readonly \App\Engine\Queue\Queue $queue,' . "\n";
            $after .= <<<'CODE'
                if (!empty($effect['webhook'])) {
                    $event = ['table'=>'{{table}}','id'=>$id,'field'=>$effect['target'],'value'=>$effect['value']];
                    foreach ([$effect['webhook'], ...($effect['destinations'] ?? [])] as $url) {
                        $job = new \{{ns}}\Jobs\StudioWebhook($url, $event, bin2hex(random_bytes(16)));
                        $this->queue->push($job, null, $effect['webhookDelay'] ?? 0);
                    }
                }

CODE;
        }
        if ($hook) {
            $deps .= '        private readonly \App\Engine\Hook\HookEngine $hooks,' . "\n";
            $after .= <<<'CODE'
                if (!empty($effect['hook'])) {
                    $this->hooks->do('studio.{{table}}.' . $effect['hook'], $id, $effect['target'], $effect['value']);
                }

CODE;
        }
        if ($notice) {
            $deps .= '        private readonly \App\Engine\Notifications\Notifications $notifications,' . "\n";
            $after .= <<<'CODE'
                if (($effect['recipient'] ?? '') !== '') {
                    $this->notifications->send($effect['recipient'], $effect['subject'], "Record #$id was saved.");
                }

CODE;
        }
        if ($email) {
            $deps .= '        private readonly \App\Engine\Mail\Mailer $mailer,' . "\n";
            $after .= <<<'CODE'
                if (!empty($effect['email'])) {
                    $message = \App\Engine\Mail\Message::create()->to($effect['email'])->subject($effect['subject'])
                        ->text("Record #$id was saved. " . $effect['target'] . ' changed to ' . $effect['value']);
                    $this->mailer->queue($message, null, (int) ($effect['delay'] ?? 0));
                }

CODE;
        }
        return [
            '{{effectDeps}}' => $deps,
            '{{effectInit}}' => $after ? '            $effects = [];' . "\n" : '',
            '{{effectMatch}}' => $after ? '                    $effects[] = $rule;' . "\n" : '',
            '{{effectAfter}}' => $after ? '            foreach ($effects as $effect) {' . "\n" . $after . "            }\n" : '',
        ];
    }
}
