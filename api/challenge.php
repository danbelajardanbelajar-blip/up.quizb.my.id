<?php
// ============================================
// api/challenge.php — Multiplayer Challenge Endpoints
// ============================================

// POST — buat tantangan baru
require_once __DIR__ . '/../includes/challenge_lifecycle.php';

function challenge_create(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $body = getBody();

    $quizId = (int)($body['quiz_id'] ?? 0);
    $challengedIds = $body['challenged_ids'] ?? [];
    $message = trim($body['message'] ?? '');

    if (!$quizId) jsonError('Quiz ID diperlukan');
    if (empty($challengedIds) || !is_array($challengedIds)) jsonError('User yang ditantang diperlukan (minimal 1)');
    if (count($challengedIds) > 5) jsonError('Maksimal hanya bisa menantang 5 orang sekaligus.');

    // Remove self from targets if exists
    $challengedIds = array_filter($challengedIds, fn($id) => (int)$id !== (int)$user['id']);
    if (empty($challengedIds)) jsonError('Tidak bisa menantang diri sendiri');

    $quiz = DB::one('SELECT id, title FROM quizzes WHERE id = ? AND is_published = 1', [$quizId]);
    if (!$quiz) jsonError('Quiz tidak ditemukan', 404);

    // Filter valid users
    $placeholders = str_repeat('?,', count($challengedIds) - 1) . '?';
    $validUsers = DB::all("SELECT id, name FROM users WHERE id IN ($placeholders) AND is_active = 1", array_values($challengedIds));
    if (empty($validUsers)) jsonError('User tidak valid', 404);

    // Create single room
    DB::execute(
        'INSERT INTO challenges (quiz_id, challenger_id, challenged_id, message, expires_at)
         VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))',
        [$quizId, $user['id'], $validUsers[0]['id'], $message ?: null]
    );
    $challengeId = (int)DB::lastId();

    // Insert participants (Host)
    DB::execute(
        "INSERT INTO challenge_participants (challenge_id, user_id, is_host, status, progress) VALUES (?, ?, 1, 'accepted', '{\"s\":0,\"q\":0,\"last_ping\":0}')",
        [$challengeId, $user['id']]
    );

    // Insert participants (Invitees)
    foreach ($validUsers as $target) {
        DB::execute(
            "INSERT INTO challenge_participants (challenge_id, user_id, is_host, status, progress) VALUES (?, ?, 0, 'pending', '{\"s\":0,\"q\":0,\"last_ping\":0}')",
            [$challengeId, $target['id']]
        );
        // Notif
        pushNotification(
            $target['id'],
            'challenge',
            $user['name'] . ' menantangmu dalam Duel! ⚔️',
            'Buktikan siapa yang tercepat di kuis "' . $quiz['title'] . '"',
            '/play/' . $quizId . '?mode=challenge&cid=' . $challengeId,
            [
                'challenge_id'    => (string)$challengeId,
                'quiz_id'         => (string)$quizId,
                'quiz_title'      => (string)$quiz['title'],
                'challenger_name' => (string)$user['name']
            ]
        );
    }

    jsonSuccess(['challenge_id' => $challengeId], 'Tantangan grup berhasil dikirim!');
}

function challenge_list(): void {
    $user = requireAuth();
    ensureChallengeDismissals();
    expirePendingChallenges();
    $incoming = DB::all("SELECT c.id, c.quiz_id, c.status, c.created_at, c.expires_at, c.message, q.total_questions, q.title AS quiz_title, u.name AS challenger_name, u.id AS challenger_id FROM challenge_participants cp INNER JOIN challenges c ON c.id = cp.challenge_id INNER JOIN quizzes q ON q.id = c.quiz_id INNER JOIN users u ON u.id = c.challenger_id WHERE cp.user_id = ? AND cp.status = 'pending' AND c.status = 'pending' AND NOT EXISTS (SELECT 1 FROM challenge_dismissals d WHERE d.user_id = cp.user_id AND d.challenge_id = c.id) ORDER BY c.created_at DESC LIMIT 20", [$user['id']]);
    
    // Fetch base challenges without heavy subqueries
    $outgoing = DB::all("SELECT c.id, c.quiz_id, c.status, c.created_at, q.title AS quiz_title, c.winner_id, w.name AS winner_name, cp.score_final, cp.time_taken FROM challenges c INNER JOIN challenge_participants cp ON cp.challenge_id = c.id AND cp.user_id = c.challenger_id INNER JOIN quizzes q ON q.id = c.quiz_id LEFT JOIN users w ON w.id = c.winner_id WHERE c.challenger_id = ? AND NOT EXISTS (SELECT 1 FROM challenge_dismissals d WHERE d.user_id = c.challenger_id AND d.challenge_id = c.id) ORDER BY c.created_at DESC LIMIT 20", [$user['id']]);
    
    $history = DB::all("SELECT c.id, c.quiz_id, c.status, c.created_at, q.title AS quiz_title, c.winner_id, w.name as winner_name, cp.score_final, cp.time_taken, cp.status as my_status, host.name AS challenger_name, c.challenger_id FROM challenge_participants cp INNER JOIN challenges c ON c.id = cp.challenge_id INNER JOIN quizzes q ON q.id = c.quiz_id LEFT JOIN users w ON w.id = c.winner_id JOIN users host ON host.id = c.challenger_id WHERE cp.user_id = ? AND cp.is_host = 0 AND (cp.status != 'pending' OR c.status != 'pending') AND NOT EXISTS (SELECT 1 FROM challenge_dismissals d WHERE d.user_id = cp.user_id AND d.challenge_id = c.id) ORDER BY c.created_at DESC LIMIT 20", [$user['id']]);
    
    // Eager load participants to calculate statistics in PHP
    $allChallengeIds = [];
    foreach ($outgoing as $o) { $allChallengeIds[$o['id']] = true; }
    foreach ($history as $h) { $allChallengeIds[$h['id']] = true; }
    $allChallengeIds = array_keys($allChallengeIds);
    
    $participantsData = [];
    if (!empty($allChallengeIds)) {
        $placeholders = str_repeat('?,', count($allChallengeIds) - 1) . '?';
        $pRows = DB::all("SELECT cp.challenge_id, cp.user_id, cp.status, cp.is_host, cp.score_final, cp.time_taken, cp.attempt_id, u.name 
                          FROM challenge_participants cp 
                          INNER JOIN users u ON u.id = cp.user_id 
                          WHERE cp.challenge_id IN ($placeholders)", 
                          $allChallengeIds);
        
        foreach ($pRows as $r) {
            $cid = $r['challenge_id'];
            if (!isset($participantsData[$cid])) {
                $participantsData[$cid] = [];
            }
            $participantsData[$cid][] = $r;
        }
    }

    // Assign stats to outgoing
    foreach ($outgoing as &$o) {
        $cid = $o['id'];
        $cParts = $participantsData[$cid] ?? [];
        
        $totalInvited = 0;
        $totalAccepted = 0;
        $totalPlayers = count($cParts);
        $participantsList = [];
        $betterCount = 0;

        foreach ($cParts as $p) {
            if ($p['is_host'] == 0) {
                $totalInvited++;
                if ($p['status'] === 'accepted') $totalAccepted++;
                $participantsList[] = ['name' => $p['name'], 'status' => $p['status'], 'is_host' => $p['is_host']];
            }
            if ($p['attempt_id'] !== null && $o['score_final'] !== null) {
                if ($p['score_final'] > $o['score_final'] || ($p['score_final'] == $o['score_final'] && $p['time_taken'] < $o['time_taken'])) {
                    $betterCount++;
                }
            }
        }
        
        $o['total_invited'] = $totalInvited;
        $o['total_accepted'] = $totalAccepted;
        $o['total_players'] = $totalPlayers;
        $o['my_rank'] = $betterCount + 1;
        $o['participants'] = $participantsList;
    }
    unset($o);

    // Assign stats to history
    foreach ($history as &$h) {
        $cid = $h['id'];
        $cParts = $participantsData[$cid] ?? [];
        
        $betterCount = 0;
        foreach ($cParts as $p) {
            if ($p['attempt_id'] !== null && $h['score_final'] !== null) {
                if ($p['score_final'] > $h['score_final'] || ($p['score_final'] == $h['score_final'] && $p['time_taken'] < $h['time_taken'])) {
                    $betterCount++;
                }
            }
        }

        $h['total_players'] = count($cParts);
        $h['my_rank'] = $betterCount + 1;
    }
    unset($h);
    
    jsonSuccess([
        'incoming' => $incoming,
        'outgoing' => $outgoing,
        'history'  => $history,
        'received' => $history
    ]);
}

function challenge_accept(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $body = getBody();
    $challengeId = (int)($body['challenge_id'] ?? 0);

    if (!$challengeId) jsonError('Challenge ID diperlukan');
    $c = respondToChallenge($challengeId, (int)$user['id'], true);

    // Beri tahu penantang utama bahwa lawan telah menerima tantangan
    if ((int)$c['challenger_id'] !== (int)$user['id']) {
        pushNotification(
            (int)$c['challenger_id'],
            'challenge_accepted',
            '⚔️ ' . $user['name'] . ' menerima tantanganmu!',
            'Tantangan duel kuis telah diterima, bersiaplah!',
            '/play/' . $c['quiz_id'] . '?mode=challenge&cid=' . $challengeId,
            [
                'challenge_id'    => (string)$challengeId,
                'quiz_id'         => (string)$c['quiz_id'],
                'challenger_name' => (string)$user['name']
            ]
        );
    }

    jsonSuccess([], 'Tantangan diterima. Menunggu yang lain...');
}

function challenge_status(): void {
    $user = requireAuth();
    $challengeId = (int)($_GET['id'] ?? 0);
    if (!$challengeId) jsonError('Challenge ID diperlukan');

    expirePendingChallenges();
    $member = DB::one('SELECT user_id FROM challenge_participants WHERE challenge_id = ? AND user_id = ?', [$challengeId, $user['id']]);
    if (!$member && $user['role'] !== 'admin') jsonError('Akses ditolak', 403);
    $c = DB::one("SELECT c.*, q.title as quiz_title, NOW() as server_now FROM challenges c JOIN quizzes q ON q.id = c.quiz_id WHERE c.id = ?", [$challengeId]);
    if (!$c) jsonError('Not found', 404);

    // Otomatis sinkronkan status 'completed' dan winner
    $totalAccepted = (int)(DB::one("SELECT COUNT(*) as c FROM challenge_participants WHERE challenge_id = ? AND status = 'accepted'", [$challengeId])['c'] ?? 0);
    $totalSubmitted = (int)(DB::one("SELECT COUNT(*) as c FROM challenge_participants WHERE challenge_id = ? AND attempt_id IS NOT NULL", [$challengeId])['c'] ?? 0);

    if ($totalAccepted > 0 && $totalSubmitted >= $totalAccepted) {
        if ($c['status'] !== 'completed' || empty($c['winner_id'])) {
            $winner = DB::one("SELECT user_id FROM challenge_participants WHERE challenge_id = ? AND attempt_id IS NOT NULL ORDER BY score_final DESC, time_taken ASC LIMIT 1", [$challengeId]);
            DB::execute("UPDATE challenges SET status = 'completed', winner_id = ? WHERE id = ?", [$winner['user_id'] ?? null, $challengeId]);
            $c['status'] = 'completed';
            $c['winner_id'] = $winner['user_id'] ?? null;
        }
    } else if ($totalSubmitted < $totalAccepted && $c['status'] === 'completed') {
        // Cek jika status sempat prematur 'completed' padahal ada lawan yang masih aktif bermain (ping < 60s)
        $now = time();
        $unsubmitted = DB::all("SELECT progress FROM challenge_participants WHERE challenge_id = ? AND attempt_id IS NULL AND status = 'accepted'", [$challengeId]);
        $hasActiveOpponent = false;
        foreach ($unsubmitted as $up) {
            $uprog = $up['progress'] ? json_decode($up['progress'], true) : null;
            if ($uprog && !empty($uprog['last_ping']) && ($now - (int)$uprog['last_ping'] < 60)) {
                $hasActiveOpponent = true;
                break;
            }
        }
        if ($hasActiveOpponent) {
            DB::execute("UPDATE challenges SET status = 'playing', winner_id = NULL WHERE id = ?", [$challengeId]);
            $c['status'] = 'playing';
            $c['winner_id'] = null;
        }
    }

    $participants = DB::all("SELECT cp.user_id, cp.status, cp.progress, cp.score_final, cp.time_taken, u.name, cp.is_host FROM challenge_participants cp JOIN users u ON u.id = cp.user_id WHERE cp.challenge_id = ?", [$challengeId]);
    
    $now = time();
    foreach ($participants as &$p) {
        $prog = $p['progress'] ? json_decode($p['progress'], true) : null;
        $p['progress_data'] = $prog;
        $p['is_submitted'] = ($p['score_final'] !== null);
        $p['live_score'] = $p['is_submitted'] ? (int)$p['score_final'] : (isset($prog['s']) ? (int)$prog['s'] : 0);
        $p['q_index'] = isset($prog['q']) ? (int)$prog['q'] : 0;
        if ($c['status'] === 'playing' && !$p['is_submitted'] && $prog && !empty($prog['last_ping'])) {
            $p['disconnected'] = ($now - (int)$prog['last_ping'] > 35);
        } else {
            $p['disconnected'] = false;
        }
    }
    unset($p);

    $c['participants'] = $participants;
    
    $c['is_participant'] = false;
    foreach ($participants as $p) {
        if ((int)$p['user_id'] === (int)$user['id']) { $c['is_participant'] = true; break; }
    }
    jsonSuccess($c);
}

function challenge_sync(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $body = getBody();
    $challengeId = (int)($body['challenge_id'] ?? 0);
    $score = (int)($body['score'] ?? 0);
    $qIndex = (int)($body['q_index'] ?? 0);
    if (!$challengeId) jsonError('Challenge ID diperlukan');
    $member = DB::one("SELECT user_id FROM challenge_participants WHERE challenge_id = ? AND user_id = ? AND status = 'accepted'", [$challengeId, $user['id']]);
    if (!$member) jsonError('Akses ditolak', 403);

    $c = DB::one("SELECT status, start_time FROM challenges WHERE id = ?", [$challengeId]);
    if (!$c) jsonError('Tantangan tidak ditemukan', 404);

    // Ambil partisipan duluan (sertakan attempt_id untuk mengecek siapa yang sudah submit)
    $participants = DB::all("SELECT cp.user_id, cp.progress, u.name, cp.score_final, cp.attempt_id FROM challenge_participants cp JOIN users u ON u.id = cp.user_id WHERE cp.challenge_id = ? AND cp.status = 'accepted'", [$challengeId]);

    $now = time();
    $needsUpdate = false;
    $myNewProgress = null;
    $totalSubmitted = 0;
    $activeCount = 0;

    // Evaluasi progress dan ping
    foreach ($participants as &$p) {
        $prog = $p['progress'] ? json_decode($p['progress'], true) : null;
        $isSubmitted = ($p['attempt_id'] !== null || $p['score_final'] !== null);
        if ($isSubmitted) {
            $totalSubmitted++;
        }
        
        if ((int)$p['user_id'] === (int)$user['id']) {
            $oldScore = isset($prog['s']) ? (int)$prog['s'] : -1;
            $oldQIndex = isset($prog['q']) ? (int)$prog['q'] : -1;
            $oldPing = isset($prog['last_ping']) ? (int)$prog['last_ping'] : 0;

            // Write-Reduction: Update DB jika skor berubah ATAU ping usang (> 8 detik)
            if ($oldScore !== $score || $oldQIndex !== $qIndex || ($now - $oldPing > 8)) {
                $needsUpdate = true;
                if (!$prog) $prog = [];
                $prog['s'] = $score;
                $prog['q'] = $qIndex;
                $prog['last_ping'] = $now;
                $myNewProgress = json_encode($prog);
                $p['progress'] = $myNewProgress; // Update state lokal untuk response
            } else {
                if (!$prog) $prog = [];
                $prog['last_ping'] = $now; // Segarkan secara virtual untuk pengecekan disconnect
            }
        }

        if ($isSubmitted) {
            // Partisipan yang sudah submit TIDAK BOLEH dianggap disconnected!
            $p['disconnected'] = false;
            $p['is_submitted'] = true;
            $activeCount++;
        } else if ($c['status'] === 'playing' && $prog && !empty($prog['last_ping'])) {
            if ($now - (int)$prog['last_ping'] > 35) {
                $p['disconnected'] = true;
            } else { 
                $p['disconnected'] = false; 
                $activeCount++; 
            }
        } else { 
            $p['disconnected'] = false; 
            $activeCount++; 
        }
        $p['progress_data'] = $prog;
    }
    unset($p);

    if ($needsUpdate && $myNewProgress !== null) {
        DB::execute("UPDATE challenge_participants SET progress = ? WHERE challenge_id = ? AND user_id = ?", [$myNewProgress, $challengeId, $user['id']]);
    }

    // Jika SEMUA partisipan telah men-submit, selesaikan game
    if (count($participants) > 0 && $totalSubmitted >= count($participants)) {
        $winner = DB::one("SELECT user_id FROM challenge_participants WHERE challenge_id = ? AND attempt_id IS NOT NULL ORDER BY score_final DESC, time_taken ASC LIMIT 1", [$challengeId]);
        DB::execute("UPDATE challenges SET status = 'completed', winner_id = ? WHERE id = ?", [$winner['user_id'] ?? null, $challengeId]);
        $c['status'] = 'completed';
    }

    jsonSuccess(['status' => $c['status'], 'start_time' => $c['start_time'], 'participants' => $participants]);
}

function challenge_submit(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $body = getBody();
    $challengeId = (int)($body['challenge_id'] ?? 0);
    $attemptId   = (int)($body['attempt_id'] ?? 0);
    if (!$challengeId || !$attemptId) jsonError('parameter diperlukan');

    $room = DB::one("SELECT c.quiz_id, c.status, cp.attempt_id FROM challenges c JOIN challenge_participants cp ON cp.challenge_id = c.id
                    WHERE c.id = ? AND cp.user_id = ? AND cp.status = 'accepted'", [$challengeId, $user['id']]);
    if (!$room) jsonError('Akses ditolak', 403);
    if (($room['status'] ?? '') !== 'playing') jsonError('Tantangan tidak sedang berlangsung', 409);
    if (!empty($room['attempt_id'])) jsonError('Anda sudah mengumpulkan hasil untuk tantangan ini', 409);
    $attempt = DB::one(
        "SELECT score, time_taken FROM attempts
         WHERE id = ? AND user_id = ? AND quiz_id = ? AND mode = 'challenge'
           AND NOT EXISTS (SELECT 1 FROM challenge_participants WHERE attempt_id = ? AND challenge_id != ?)",
        [$attemptId, $user['id'], $room['quiz_id'], $attemptId, $challengeId]
    );
    if (!$attempt) jsonError('Attempt invalid', 404);

    $pdo = DB::conn();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("SELECT id FROM challenges WHERE id = ? FOR UPDATE")->execute([$challengeId]);
        DB::execute("UPDATE challenge_participants SET attempt_id = ?, score_final = ?, time_taken = ? WHERE challenge_id = ? AND user_id = ?", [$attemptId, $attempt['score'], $attempt['time_taken'], $challengeId, $user['id']]);

        $totalAccepted = DB::one("SELECT COUNT(*) as c FROM challenge_participants WHERE challenge_id = ? AND status = 'accepted'", [$challengeId])['c'];
        $totalSubmitted = DB::one("SELECT COUNT(*) as c FROM challenge_participants WHERE challenge_id = ? AND attempt_id IS NOT NULL", [$challengeId])['c'];

        if ($totalSubmitted >= $totalAccepted) {
            $winner = DB::one("SELECT user_id FROM challenge_participants WHERE challenge_id = ? AND attempt_id IS NOT NULL ORDER BY score_final DESC, time_taken ASC LIMIT 1", [$challengeId]);
            DB::execute("UPDATE challenges SET status = 'completed', winner_id = ? WHERE id = ?", [$winner['user_id'] ?? null, $challengeId]);
        }
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    jsonSuccess([], 'Tersubmit');
}


function challenge_search_users(): void {
    $user = requireAuth();
    $q = trim($_GET['q'] ?? '');
    if (strlen($q) < 2) jsonSuccess([]);

    $results = DB::all(
        "SELECT id, name, email FROM users 
         WHERE (name LIKE ? OR email LIKE ?) AND id != ? AND is_active = 1 
         ORDER BY name ASC LIMIT 10",
        ['%' . $q . '%', '%' . $q . '%', $user['id']]
    );
    jsonSuccess($results);
}


function challenge_delete(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'DELETE') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $challengeId = (int)($_GET['id'] ?? 0);
    if (!$challengeId) jsonError('Challenge ID diperlukan');

    expirePendingChallenges();
    $c = DB::one("SELECT id, challenger_id, status FROM challenges WHERE id = ?", [$challengeId]);
    if (!$c) jsonError('Tantangan tidak ditemukan', 404);
    $participant = DB::one('SELECT status FROM challenge_participants WHERE challenge_id = ? AND user_id = ?', [$challengeId, $user['id']]);
    if (!$participant && $user['role'] !== 'admin') jsonError('Akses ditolak', 403);
    if ((int)$c['challenger_id'] !== (int)$user['id'] && $user['role'] !== 'admin') {
        // Participants hide their own card; they cannot delete anyone else's game.
        ensureChallengeDismissals();
        if ($c['status'] === 'pending' && $participant['status'] === 'pending') respondToChallenge($challengeId, (int)$user['id'], false);
        DB::execute('INSERT IGNORE INTO challenge_dismissals (user_id, challenge_id) VALUES (?, ?)', [$user['id'], $challengeId]);
    } else {
        if ($c['status'] === 'playing') jsonError('Tantangan sedang berlangsung dan tidak dapat dihapus.', 409);
        ensureChallengeDismissals();
        $pdo = DB::conn();
        $pdo->beginTransaction();
        try {
            $lockedRoom = DB::one('SELECT status FROM challenges WHERE id = ? FOR UPDATE', [$challengeId]);
            if (!$lockedRoom || $lockedRoom['status'] === 'playing') {
                $pdo->rollBack();
                jsonError('Tantangan tidak dapat dihapus saat ini.', 409);
            }
            DB::execute('DELETE FROM challenge_participants WHERE challenge_id = ?', [$challengeId]);
            DB::execute('DELETE FROM challenges WHERE id = ?', [$challengeId]);
            DB::execute('DELETE FROM challenge_dismissals WHERE challenge_id = ?', [$challengeId]);
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    jsonSuccess([], 'Tantangan berhasil dihapus.');
}


function challenge_decline(): void {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonError('Method not allowed', 405);
    $user = requireAuth();
    $body = getBody();
    $challengeId = (int)($body['challenge_id'] ?? 0);

    if (!$challengeId) jsonError('Challenge ID diperlukan');
    respondToChallenge($challengeId, (int)$user['id'], false);

    jsonSuccess([], 'Tantangan ditolak.');
}

