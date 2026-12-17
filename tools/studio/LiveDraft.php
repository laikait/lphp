<?php

declare(strict_types=1);

/** Local, short-lived builder sessions. The client keeps its unsent draft on conflict. */
final class LiveDraft
{
    public static function sync(string $root, array $input): array
    {
        $id = $input['client'];
        $label = trim($input['label']);
        $scope = $input['scope'];
        if (!preg_match('/^[a-f0-9-]{36}$/D', $id) || !$label || strlen($label) > 50 || strlen($scope) > 1024) {
            throw new InvalidArgumentException('Enter a short editor name and a valid session.');
        }
        $folder = $root;
        foreach (['system','Backups','studio-live'] as $name) {
            $folder .= '/' . $name;
            if (is_link($folder) || (!is_dir($folder) && !mkdir($folder, 0700)) || realpath($folder) !== $folder) {
                throw new RuntimeException('Choose a local collaboration folder.');
            }
        }
        $lock = fopen($folder, 'r');
        if (!$lock || !flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock shared drafts.');
        }
        $tmp = null;
        try {
            $path = $folder . '/' . hash('sha256', $scope) . '.json';
            if (is_link($path)) {
                throw new RuntimeException('Invalid shared draft path.');
            }
            $room = is_file($path) ? json_decode(file_get_contents($path), true, 8, JSON_THROW_ON_ERROR) : [];
            $people = array_filter($room['people'] ?? [], static fn($member) => $member['time'] >= time() - 30);
            if (!$people) {
                $room = [];
            }
            if (!empty($input['leave'])) {
                unset($people[$id]);
                if (!$people) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                    return [];
                }
            } else {
                $people[$id] = ['label' => $label,'time' => time()];
            }
            $locks = array_intersect_key($room['locks'] ?? [], $people);
            $blocked = null;
            $restore = null;
            if (isset($people[$id])) {
                $pointer = $input['pointer'] ?? null;
                if (is_array($pointer) && count($pointer) === 2 && is_int($pointer[0]) && is_int($pointer[1]) && min($pointer) >= 0 && max($pointer) <= 1000) {
                    $people[$id]['pointer'] = $pointer;
                }
                if (isset($input['comment'])) {
                    $comment = trim($input['comment']);
                    if (!$comment || strlen($comment) > 500) {
                        throw new RuntimeException('Keep comments under 500 bytes.');
                    }
                    $room['comments'][] = $label . ' · ' . $comment;
                    $room['comments'] = array_slice($room['comments'], -30);
                }
                if (isset($input['lock'])) {
                    $index = $input['lock'];
                    if ($index === -1) {
                        unset($locks[$id]);
                    } elseif (is_int($index) && $index >= 0 && $index < 500 && !in_array($index, $locks, true) && ($room['revision'] ?? '') === $input['base']) {
                        $locks[$id] = $index;
                    }
                }
                foreach ($room['history'] ?? [] as $version) {
                    if (($input['restore'] ?? '') === $version['id']) {
                        $restore = $version['body'];
                    }
                }
            }
            $room['locks'] = $locks;
            $room['people'] = $people;
            $current = $room['revision'] ?? '';
            $accepted = false;
            if (isset($input['body']) && empty($input['leave']) && $current === $input['base']) {
                $body = $input['body'];
                if (!is_string($body) || strlen($body) > 500000 || !is_array(json_decode($body, true, 32, JSON_THROW_ON_ERROR))) {
                    throw new RuntimeException('Share a builder draft up to 500 KB.');
                }
                if (isset($room['body'])) {
                    $old = json_decode($room['body'], true, 32, JSON_THROW_ON_ERROR);
                    $new = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                    foreach ($locks as $owner => $index) {
                        if ($owner === $id) {
                            continue;
                        }
                        foreach (['design','fields'] as $key) {
                            $previous = $key === 'design' ? ($old['design']['blocks'] ?? []) : ($old['fields'] ?? []);
                            $proposed = $key === 'design' ? ($new['design']['blocks'] ?? []) : ($new['fields'] ?? []);
                            if (($previous[$index] ?? null) !== ($proposed[$index] ?? null)) {
                                $blocked = $people[$owner]['label'];
                                break 2;
                            }
                        }
                    }
                }
            }
            if (isset($body) && $blocked === null) {
                if (isset($room['body']) && $room['body'] !== $body) {
                    $room['history'][] = ['id' => bin2hex(random_bytes(8)),'label' => ($room['author'] ?? 'Editor') . ' · ' . gmdate('H:i:s') . ' UTC','body' => $room['body']];
                    $room['history'] = array_slice($room['history'], -5);
                }
                $room['author'] = $label;
                $room['body'] = $body;
                $room['revision'] = hash('sha256', $body);
                $accepted = true;
            }
            $encoded = json_encode($room, JSON_THROW_ON_ERROR);
            $tmp = tempnam($folder, 'live-');
            if (!$tmp || dirname($tmp) !== $folder || file_put_contents($tmp, $encoded) !== strlen($encoded) || !rename($tmp, $path)) {
                throw new RuntimeException('Could not synchronize the draft.');
            }
            $revision = $room['revision'] ?? '';
            $members = [];
            foreach ($people as $client => $member) {
                $members[] = ['label' => $member['label'],'self' => $client === $id,'lock' => $locks[$client] ?? null,'pointer' => $member['pointer'] ?? null];
            }
            $history = array_map(static fn($v) => ['id' => $v['id'],'label' => $v['label']], $room['history'] ?? []);
            return compact('members', 'history', 'restore', 'blocked') + ['comments' => $room['comments'] ?? [],'revision' => $revision,'people' => array_column($people, 'label'),'accepted' => $accepted,
                'body' => !$accepted && $revision !== $input['base'] ? ($room['body'] ?? null) : null];
        } finally {
            if ($tmp && is_file($tmp)) {
                unlink($tmp);
            }
            fclose($lock);
        }
    }
}
