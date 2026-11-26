<?php
declare(strict_types=1);

namespace EduPlay\Seeds;

use EduPlay\Database;
use PDO;

/**
 * Populates NGO profile placeholder, cosmetics, achievements, 13 legal policy templates,
 * and a clearly labeled demonstration question bank (is_demo = 1) across all 50 stages & 12 formats.
 */
final class DemoSeeder
{
    public static function run(?PDO $pdo = null): void
    {
        $pdo = $pdo ?? Database::pdo();
        $now = Database::nowSql();

        // 1. NGO Profile (Configurable placeholder)
        $cnt = (int)$pdo->query('SELECT COUNT(*) FROM ngo_profiles')->fetchColumn();
        if ($cnt === 0) {
            $pdo->prepare(
                'INSERT INTO ngo_profiles (name, registration_number, tagline, address, contact_email, website, signatory_name, signatory_title, is_active, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)'
            )->execute([
                'EduPlay Foundation (Demo NGO Profile — Configure Before Launch)',
                'NGO-REG-PENDING-CONFIG',
                'Play to Learn. Learn to Lead.',
                'Configure verified NGO registered office address in Admin > NGO Profile',
                'grievance@yourdomain.com',
                'https://yourdomain.com/eduplay/',
                'Authorized Signatory (Configure)',
                'Program Director',
                $now,
            ]);
        }

        // 2. Cosmetic Items
        $cosmetics = [
            ['scholar-owl', 'avatar', 'Scholar Owl', 'Classic wise owl companion avatar.', 0, 'owl'],
            ['space-explorer', 'avatar', 'ISRO Explorer', 'Inspired by India\'s space pioneers.', 15000, 'astronaut'],
            ['civic-leader', 'avatar', 'Civic Steward', 'Emblem of ethical public leadership.', 25000, 'leader'],
            ['royal-indigo', 'theme', 'Royal Indigo', 'Signature EduPlay purple and navy theme.', 0, 'indigo'],
            ['emerald-grove', 'theme', 'Emerald Grove', 'Fresh nature-inspired learning palette.', 10000, 'emerald'],
            ['golden-dawn', 'theme', 'Golden Dawn', 'Warm celebratory gold accent theme.', 20000, 'gold'],
            ['first-spark', 'badge', 'First Spark Badge', 'Display badge for early achievers.', 5000, 'spark'],
            ['ethics-guardian', 'badge', 'Ethics Guardian', 'Unlocked by Future Leaders learners.', 30000, 'shield'],
        ];
        $cStmt = Database::isSqlite()
            ? $pdo->prepare('INSERT OR IGNORE INTO cosmetic_items (slug, category, name, description, cost_micro, asset_key, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)')
            : $pdo->prepare('INSERT IGNORE INTO cosmetic_items (slug, category, name, description, cost_micro, asset_key, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)');
        foreach ($cosmetics as $c) {
            $cStmt->execute($c);
        }

        // 3. Achievements
        $achievements = [
            ['first-stage', 'First Milestone', 'Complete your first learning stage.', 'star', 'stages_completed', 1],
            ['foundation-graduate', 'Foundation Explorer', 'Complete all 5 solo foundation stages.', 'compass', 'stages_completed', 5],
            ['quarter-century', '25 Stages Mastered', 'Complete 25 learning stages across EduPlay.', 'trophy', 'stages_completed', 25],
            ['all-50-champion', 'EduPlay 50-Stage Scholar', 'Complete all 50 learning stages.', 'award', 'stages_completed', 50],
            ['streak-3', '3-Day Learning Streak', 'Practice and learn for 3 consecutive days.', 'flame', 'daily_streak', 3],
        ];
        $aStmt = Database::isSqlite()
            ? $pdo->prepare('INSERT OR IGNORE INTO achievements (slug, title, description, icon, criteria_type, criteria_value, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)')
            : $pdo->prepare('INSERT IGNORE INTO achievements (slug, title, description, icon, criteria_type, criteria_value, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)');
        foreach ($achievements as $a) {
            $aStmt->execute($a);
        }

        // 4. All 13 Editable Legal & Privacy Policy Templates (Flagged for qualified legal review)
        $policies = [
            ['privacy-policy', 'Privacy Policy', 'Explains data collection, DPDP Act 2023 compliance, purpose limitation, retention, and user rights.'],
            ['terms-and-conditions', 'Terms & Conditions', 'Governs free educational use of EduPlay, acceptable conduct, and non-monetary nature.'],
            ['cookie-policy', 'Cookie Policy', 'Details essential session/CSRF cookies vs optional analytics preferences.'],
            ['refund-policy', 'Refund Policy', 'EduPlay is 100% free with no paid entry, purchases, or monetary transactions; no payments are collected.'],
            ['childrens-privacy-policy', 'Children\'s Privacy Policy', 'Covers age screening, verifiable parental consent for under-18 students, and zero behavioral ads.'],
            ['fair-play-policy', 'Fair Play Policy', 'Prohibits collusion, bots, multiple accounts, and automated farming; explains server-authoritative scoring.'],
            ['token-reward-policy', 'Learning Token and Reward Policy', 'Defines tokens as non-monetary educational achievement points with zero cash or transfer value.'],
            ['certificate-medal-policy', 'Certificate and Medal Policy', 'Explains 50-stage eligibility, NGO verification, QR verification, and guardian-assisted medal shipping.'],
            ['acceptable-use-policy', 'Acceptable Use Policy', 'Defines respectful educational conduct and content reporting rules.'],
            ['accessibility-statement', 'Accessibility Statement', 'Documents WCAG 2.2 AA commitment, keyboard navigation, reduced motion, and timer accommodations.'],
            ['copyright-content-policy', 'Copyright and Content Policy', 'Covers original educational content licensing and takedown contact procedures.'],
            ['account-deletion-policy', 'Account Deletion Policy', 'Explains immediate self-service deletion and personal data anonymization.'],
            ['grievance-contact', 'Grievance and Contact Information', 'Provides Data Protection / Grievance Officer contact placeholders for DPDP compliance.'],
        ];
        $lStmt = Database::isSqlite()
            ? $pdo->prepare('INSERT OR IGNORE INTO legal_documents (slug, title, version, content_md, requires_legal_review, is_published, published_at, updated_at) VALUES (?, ?, ?, ?, 1, 1, ?, ?)')
            : $pdo->prepare('INSERT IGNORE INTO legal_documents (slug, title, version, content_md, requires_legal_review, is_published, published_at, updated_at) VALUES (?, ?, ?, ?, 1, 1, ?, ?)');
        foreach ($policies as [$slug, $title, $summary]) {
            $md = "# {$title}\n\n> **LEGAL REVIEW NOTICE:** This template must be reviewed and customized by qualified legal counsel with your verified NGO / entity details before public launch.\n\n## Overview\n{$summary}\n\n## Key Commitments\n- **Free Educational Platform:** EduPlay has no betting, wagering, paid entry, or monetary token exchange.\n- **Data Minimization & DPDP Alignment:** We collect only data necessary for educational delivery, safety, and verifiable parental consent for minors under 18.\n- **No Behavioral Advertising:** Children's data is never sold or used for targeted advertising.\n- **Contact:** Update this section with your verified Grievance Officer email and registered NGO address.";
            $lStmt->execute([$slug, $title, '1.0', $md, $now, $now]);
        }

        // 5. Demonstration Question Bank (is_demo = 1) across all 12 formats & all 50 stages
        $qCount = (int)$pdo->query('SELECT COUNT(*) FROM questions')->fetchColumn();
        if ($qCount > 0) {
            return;
        }

        $showcaseQuestions = [
            // Format 1: mcq (Stage 1)
            [1, 1, 'mcq', 'easy', 'Which planet is known as the Red Planet in our Solar System?', 'Mars appears reddish because of iron oxide (rust) on its surface.', [
                ['A', 'Venus', false, null],
                ['B', 'Mars', true, null],
                ['C', 'Jupiter', false, null],
                ['D', 'Saturn', false, null],
            ]],
            // Format 2: true_false (Stage 1)
            [4, 1, 'true_false', 'easy', 'True or False: Plants release oxygen during photosynthesis in sunlight.', 'During photosynthesis, green plants convert carbon dioxide and water into glucose and oxygen using sunlight.', [
                ['TRUE', 'True', true, null],
                ['FALSE', 'False', false, null],
            ]],
            // Format 3: math (Stage 2)
            [2, 2, 'math', 'easy', 'If a student reads 18 pages each day for 5 days, how many pages do they read in total?', '18 × 5 = 90 pages.', [
                ['90', '90', true, null],
                ['85', '85', false, null],
                ['95', '95', false, null],
                ['80', '80', false, null],
            ]],
            // Format 4: pattern (Stage 2)
            [11, 2, 'pattern', 'easy', 'Find the next number in the pattern: 3, 6, 12, 24, ?', 'Each number is multiplied by 2: 24 × 2 = 48.', [
                ['A', '36', false, null],
                ['B', '42', false, null],
                ['C', '48', true, null],
                ['D', '54', false, null],
            ]],
            // Format 5: word_build (Stage 3)
            [3, 3, 'word_build', 'easy', 'Build the correct English word meaning "the ability to read and write" using the letters: L-I-T-E-R-A-C-Y.', 'LITERACY means the ability to read and write.', [
                ['LITERACY', 'LITERACY', true, ['tiles' => ['L','I','T','E','R','A','C','Y']]],
                ['LIBERTY', 'LIBERTY', false, null],
                ['CLARITY', 'CLARITY', false, null],
            ]],
            // Format 6: image_id (Stage 4)
            [13, 4, 'image_id', 'easy', 'Identify this national emblem feature of India: four Asiatic lions standing back to back on an abacus.', 'The Lion Capital of Ashoka at Sarnath was adopted as the National Emblem of India.', [
                ['A', 'Lion Capital of Ashoka', true, ['svg_badge' => 'ashoka-lion']],
                ['B', 'Gateway of India', false, null],
                ['C', 'Konark Sun Wheel', false, null],
                ['D', 'Sanchi Stupa', false, null],
            ]],
            // Format 7: map_quiz (Stage 4)
            [6, 4, 'map_quiz', 'easy', 'Which river is the longest river flowing entirely within India?', 'The Godavari is the longest river flowing entirely within India (often called Dakshin Ganga).', [
                ['A', 'Godavari', true, ['region' => 'Peninsular India']],
                ['B', 'Kaveri', false, null],
                ['C', 'Narmada', false, null],
                ['D', 'Yamuna', false, null],
            ]],
            // Format 8: memory_match (Stage 5)
            [1, 5, 'memory_match', 'easy', 'Match each Indian scientist with their famous contribution.', 'C.V. Raman discovered the Raman Effect; Vikram Sarabhai founded India\'s space program.', [
                ['S1', 'C.V. Raman', false, ['pair_id' => 'p1']],
                ['C1', 'Raman Effect (Light Scattering)', false, ['pair_id' => 'p1']],
                ['S2', 'Vikram Sarabhai', false, ['pair_id' => 'p2']],
                ['C2', 'Father of Indian Space Program', false, ['pair_id' => 'p2']],
            ]],
            // Format 9: timeline (Stage 5)
            [5, 5, 'timeline', 'easy', 'Arrange these Indian historical milestones from earliest to latest.', '1947 Independence → 1950 Constitution → 1975 Aryabhata satellite.', [
                ['E1', 'India gains Independence (1947)', false, ['correct_order' => 1]],
                ['E2', 'Constitution of India comes into force (1950)', false, ['correct_order' => 2]],
                ['E3', 'Aryabhata satellite launched (1975)', false, ['correct_order' => 3]],
            ]],
            // Format 10: accessible_sort (Stage 6)
            [10, 6, 'accessible_sort', 'easy', 'Order the layers of Earth\'s atmosphere from closest to the surface to farthest.', 'Troposphere is lowest, followed by Stratosphere, then Mesosphere.', [
                ['L1', 'Troposphere (Weather layer)', false, ['correct_order' => 1]],
                ['L2', 'Stratosphere (Ozone layer)', false, ['correct_order' => 2]],
                ['L3', 'Mesosphere', false, ['correct_order' => 3]],
            ]],
            // Format 11: scenario (Stage 41)
            [14, 41, 'scenario', 'hard', 'Scenario: A municipality plans to clear a public park without public notice. Which Constitutional Fundamental Right is most relevant to citizens seeking legal remedy?', 'Article 32 (Right to Constitutional Remedies) and Article 21 (Right to Life including clean environment) protect citizens.', [
                ['A', 'Article 32 & Article 21 Constitutional Remedies', true, null],
                ['B', 'Article 370', false, null],
                ['C', 'Article 110 Money Bill', false, null],
                ['D', 'Article 352 Emergency', false, null],
            ]],
            // Format 12: governance_case (Stage 48)
            [17, 48, 'governance_case', 'expert', 'Governance Case: As a District Collector, you discover a relative\'s firm bid for a relief supply contract. What is the ethical administrative action?', 'Recuse yourself immediately, disclose the conflict of interest in writing, and ensure independent transparent evaluation.', [
                ['A', 'Disclose conflict of interest and recuse from the tender committee', true, null],
                ['B', 'Approve the bid quietly if the price is lowest', false, null],
                ['C', 'Cancel the entire relief program', false, null],
                ['D', 'Delegate verbally without written record', false, null],
            ]],
        ];

        $qIns = $pdo->prepare(
            "INSERT INTO questions (subject_id, stage_id, question_type, difficulty, prompt_text, explanation, age_suitability, source_name, review_status, is_ai_generated, is_demo, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, 'all', 'EduPlay Demonstration Seed', 'published', 0, 1, ?, ?)"
        );
        $oIns = $pdo->prepare(
            'INSERT INTO question_options (question_id, option_key, option_text, is_correct, sort_order, meta_json)
             VALUES (?, ?, ?, ?, ?, ?)'
        );

        foreach ($showcaseQuestions as $item) {
            [$subId, $stageId, $type, $diff, $prompt, $expl, $opts] = $item;
            $qIns->execute([$subId, $stageId, $type, $diff, $prompt, $expl, $now, $now]);
            $qid = (int)$pdo->lastInsertId();
            foreach ($opts as $idx => $o) {
                $oIns->execute([$qid, $o[0], $o[1], $o[2] ? 1 : 0, $idx + 1, $o[3] ? json_encode($o[3]) : null]);
            }
        }

        // Ensure every stage 1..50 has at least 5 playable demonstration questions
        $stageRows = $pdo->query('SELECT id, stage_number, world_name, title, difficulty, is_upsc_inspired FROM stages ORDER BY stage_number ASC')->fetchAll();
        $topicPool = [
            [1, 'mcq', 'Which Indian city is known as the "Silicon Valley of India" for its technology ecosystem?', 'Bengaluru', ['Mumbai', 'Hyderabad', 'Pune'], 'Bengaluru is widely recognized as India\'s leading IT and technology hub.'],
            [2, 'math', 'What is 15% of 200?', '30', ['25', '35', '40'], '15% of 200 = (15/100) × 200 = 30.'],
            [4, 'true_false', 'True or False: Sound travels faster in water than in air.', 'True', ['False'], 'Sound waves travel faster in denser mediums like water (~1,480 m/s) than in air (~343 m/s).'],
            [6, 'mcq', 'Which mountain range forms the northern boundary of the Indian subcontinent?', 'Himalayas', ['Western Ghats', 'Aravalli', 'Vindhyas'], 'The Himalayas form India\'s northern mountain barrier.'],
            [7, 'mcq', 'In which sport did Neeraj Chopra win India\'s first Olympic athletics gold medal?', 'Javelin Throw', ['Shooting', 'Wrestling', 'Boxing'], 'Neeraj Chopra won gold in Men\'s Javelin Throw at Tokyo 2020.'],
            [8, 'mcq', 'What does HTTP stand for on the World Wide Web?', 'HyperText Transfer Protocol', ['High Tech Text Program', 'Hyperlink Transmission Tool', 'Home Terminal Text Path'], 'HTTP stands for HyperText Transfer Protocol.'],
            [12, 'true_false', 'True or False: Sharing your One-Time Password (OTP) with someone claiming to be bank support is unsafe.', 'True', ['False'], 'Never share OTPs or PINs; legitimate banks never ask for your OTP.'],
            [14, 'mcq', 'Which part of the Indian Constitution contains Fundamental Rights?', 'Part III', ['Part I', 'Part IV', 'Part IX'], 'Part III (Articles 12–35) guarantees Fundamental Rights.'],
            [16, 'mcq', 'Which constitutional body conducts elections to Parliament and State Legislatures in India?', 'Election Commission of India', ['NITI Aayog', 'Finance Commission', 'UPSC'], 'Article 324 vests election superintendence in the Election Commission of India.'],
            [17, 'mcq', 'In public service ethics, what does "probity" primarily mean?', 'Uprightness, honesty, and integrity in public life', ['Speed over accuracy', 'Secrecy in all budgets', 'Personal loyalty'], 'Probity means adherence to the highest standards of integrity and honesty.'],
        ];

        foreach ($stageRows as $st) {
            $sid = (int)$st['id'];
            $existingCntStmt = $pdo->prepare('SELECT COUNT(*) FROM questions WHERE stage_id = ?');
            $existingCntStmt->execute([$sid]);
            $have = (int)$existingCntStmt->fetchColumn();
            $need = max(0, 5 - $have);

            for ($i = 0; $i < $need; $i++) {
                $idx = ($sid + $i) % count($topicPool);
                if ((int)$st['is_upsc_inspired'] === 1) {
                    $idx = 7 + (($sid + $i) % 3); // Focus on Constitution, Governance, Ethics for Stages 41-50
                }
                [$subId, $qType, $qPrompt, $correctText, $wrongList, $expl] = $topicPool[$idx];
                $prompt = "[Demo Stage {$st['stage_number']}] " . $qPrompt;

                $qIns->execute([$subId, $sid, $qType, $st['difficulty'], $prompt, $expl, $now, $now]);
                $qid = (int)$pdo->lastInsertId();

                if ($qType === 'true_false') {
                    $oIns->execute([$qid, 'TRUE', 'True', $correctText === 'True' ? 1 : 0, 1, null]);
                    $oIns->execute([$qid, 'FALSE', 'False', $correctText === 'False' ? 1 : 0, 2, null]);
                } else {
                    $allOpts = array_merge([$correctText], $wrongList);
                    foreach ($allOpts as $oIdx => $optText) {
                        $key = chr(65 + $oIdx);
                        $oIns->execute([$qid, $key, $optText, $oIdx === 0 ? 1 : 0, $oIdx + 1, null]);
                    }
                }
            }
        }
    }
}
