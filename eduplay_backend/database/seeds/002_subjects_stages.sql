-- Seed 002: Subjects, Topics, and All 50 Learning Stages across 6 Worlds

INSERT IGNORE INTO subjects (id, slug, name, icon, color_hex, sort_order) VALUES
(1, 'general-knowledge', 'General Knowledge', 'globe', '#7154E8', 1),
(2, 'mathematics', 'Mathematics', 'calculator', '#22C99A', 2),
(3, 'english', 'English & Language', 'book-open', '#3B82F6', 3),
(4, 'science', 'Science', 'flask', '#10B981', 4),
(5, 'history', 'History', 'landmark', '#F5B942', 5),
(6, 'geography', 'Geography', 'map', '#06B6D4', 6),
(7, 'sports', 'Sports & Athletics', 'trophy', '#F97316', 7),
(8, 'computer-science', 'Computer Science', 'cpu', '#6366F1', 8),
(9, 'financial-literacy', 'Financial Literacy', 'wallet', '#14B8A6', 9),
(10, 'environment', 'Environmental Education', 'leaf', '#22C55E', 10),
(11, 'reasoning', 'Logical Reasoning', 'brain', '#8B5CF6', 11),
(12, 'digital-safety', 'Digital Safety', 'shield', '#EC4899', 12),
(13, 'indian-culture', 'Indian Culture & Heritage', 'sparkles', '#F59E0B', 13),
(14, 'constitution', 'Indian Constitution', 'scale', '#7154E8', 14),
(15, 'economics', 'Economics', 'trending-up', '#0EA5E9', 15),
(16, 'governance', 'Public Governance', 'building', '#64748B', 16),
(17, 'ethics', 'Ethics & Integrity', 'heart-handshake', '#E11D48', 17),
(18, 'civil-services', 'Civil Services Foundation', 'award', '#11182C', 18);

-- World 1: Foundation Explorer (Stages 1-5, Solo, Easy)
INSERT IGNORE INTO stages (id, stage_number, world_number, world_name, title, description, mode, difficulty, min_players, max_players, question_count, passing_score_pct, time_per_question_sec, prerequisite_stage_id, reward_tokens, is_upsc_inspired) VALUES
(1, 1, 1, 'Foundation Explorer', 'First Steps in Knowledge', 'Build confidence with foundational general knowledge and everyday science.', 'solo', 'easy', 1, 1, 5, 60, 45, NULL, 5.00, 0),
(2, 2, 1, 'Foundation Explorer', 'Number & Logic Basics', 'Sharpen arithmetic, patterns, and logical thinking skills.', 'solo', 'easy', 1, 1, 5, 60, 45, 1, 5.00, 0),
(3, 3, 1, 'Foundation Explorer', 'Words, Reading & Safety', 'Explore English vocabulary, comprehension, and safe online habits.', 'solo', 'easy', 1, 1, 5, 60, 45, 2, 5.00, 0),
(4, 4, 1, 'Foundation Explorer', 'Our Earth & Heritage', 'Discover India''s geography, festivals, and environmental stewardship.', 'solo', 'easy', 1, 1, 5, 60, 45, 3, 5.00, 0),
(5, 5, 1, 'Foundation Explorer', 'Explorer Milestone', 'A balanced solo challenge across sports, science, and civic values.', 'solo', 'easy', 1, 1, 5, 60, 45, 4, 5.00, 0);

-- World 2: Knowledge Adventurer (Stages 6-15, Multiplayer 2-4, Easy/Medium)
INSERT IGNORE INTO stages (id, stage_number, world_number, world_name, title, description, mode, difficulty, min_players, max_players, question_count, passing_score_pct, time_per_question_sec, prerequisite_stage_id, reward_tokens, is_upsc_inspired) VALUES
(6, 6, 2, 'Knowledge Adventurer', 'Multiplayer Arena Debut', 'Enter your first collaborative multiplayer quiz on Indian & world basics.', 'multiplayer', 'easy', 2, 4, 5, 60, 35, 5, 5.00, 0),
(7, 7, 2, 'Knowledge Adventurer', 'Mental Math Sprint', 'Solve fractions, percentages, and number puzzles with peers.', 'multiplayer', 'easy', 2, 4, 5, 60, 35, 6, 5.00, 0),
(8, 8, 2, 'Knowledge Adventurer', 'Language & Grammar Quest', 'Master synonyms, antonyms, idioms, and word building.', 'multiplayer', 'easy', 2, 4, 5, 60, 35, 7, 5.00, 0),
(9, 9, 2, 'Knowledge Adventurer', 'Sports & Olympics Trivia', 'Celebrate Indian athletes, Olympic history, and sportsmanship.', 'multiplayer', 'easy', 2, 4, 5, 60, 35, 8, 5.00, 0),
(10, 10, 2, 'Knowledge Adventurer', 'Digital Citizens', 'Navigate cyber hygiene, privacy, and responsible technology use.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 9, 5.00, 0),
(11, 11, 2, 'Knowledge Adventurer', 'Smart Money Habits', 'Learn budgeting, saving, banking basics, and digital payments.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 10, 5.00, 0),
(12, 12, 2, 'Knowledge Adventurer', 'Pattern & Puzzle Lab', 'Decode sequences, analogies, and visual-spatial reasoning.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 11, 5.00, 0),
(13, 13, 2, 'Knowledge Adventurer', 'Ancient & Medieval India', 'Trace timelines from the Indus Valley to medieval dynasties.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 12, 5.00, 0),
(14, 14, 2, 'Knowledge Adventurer', 'Maps & Landmarks', 'Identify Indian states, rivers, mountain ranges, and capitals.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 13, 5.00, 0),
(15, 15, 2, 'Knowledge Adventurer', 'Adventurer Summit', 'Multi-subject mastery checkpoint to unlock Science & Discovery.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 14, 5.00, 0);

-- World 3: Science & Discovery (Stages 16-25, Multiplayer 2-4, Medium)
INSERT IGNORE INTO stages (id, stage_number, world_number, world_name, title, description, mode, difficulty, min_players, max_players, question_count, passing_score_pct, time_per_question_sec, prerequisite_stage_id, reward_tokens, is_upsc_inspired) VALUES
(16, 16, 3, 'Science & Discovery', 'Matter & Energy', 'Explore physics fundamentals: force, motion, light, and electricity.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 15, 5.00, 0),
(17, 17, 3, 'Science & Discovery', 'Living World & Biology', 'Understand cells, ecosystems, nutrition, and human physiology.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 16, 5.00, 0),
(18, 18, 3, 'Science & Discovery', 'Elements & Reactions', 'Chemistry essentials: acids, bases, periodic trends, and everyday reactions.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 17, 5.00, 0),
(19, 19, 3, 'Science & Discovery', 'ISRO & Space Exploration', 'Celebrate India''s space missions, satellites, and astronomy.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 18, 5.00, 0),
(20, 20, 3, 'Science & Discovery', 'Computing & Algorithms', 'Binary logic, data structures, networks, and responsible AI.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 19, 5.00, 0),
(21, 21, 3, 'Science & Discovery', 'Climate & Sustainability', 'Biodiversity, renewable energy, conservation, and climate science.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 20, 5.00, 0),
(22, 22, 3, 'Science & Discovery', 'Applied Algebra & Geometry', 'Linear equations, triangles, mensuration, and coordinate geometry.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 21, 5.00, 0),
(23, 23, 3, 'Science & Discovery', 'Scientific Method & Memory', 'Experiment design, hypothesis testing, and concept matching.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 22, 5.00, 0),
(24, 24, 3, 'Science & Discovery', 'Inventions That Shaped India', 'Great Indian scientists, discoveries, and technological milestones.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 23, 5.00, 0),
(25, 25, 3, 'Science & Discovery', 'Discovery Laureate', 'Capstone science & mathematics multiplayer challenge.', 'multiplayer', 'medium', 2, 4, 5, 60, 35, 24, 5.00, 0);

-- World 4: Master of Knowledge (Stages 26-35, Multiplayer 2-4, Medium/Hard)
INSERT IGNORE INTO stages (id, stage_number, world_number, world_name, title, description, mode, difficulty, min_players, max_players, question_count, passing_score_pct, time_per_question_sec, prerequisite_stage_id, reward_tokens, is_upsc_inspired) VALUES
(26, 26, 4, 'Master of Knowledge', 'Probability & Data Literacy', 'Interpret charts, averages, permutations, and probability.', 'multiplayer', 'medium', 2, 4, 5, 60, 30, 25, 5.00, 0),
(27, 27, 4, 'Master of Knowledge', 'Critical Reasoning', 'Syllogisms, assumptions, cause-effect, and analytical deductions.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 26, 5.00, 0),
(28, 28, 4, 'Master of Knowledge', 'Modern Indian History', 'Freedom struggle, social reformers, and post-independence milestones.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 27, 5.00, 0),
(29, 29, 4, 'Master of Knowledge', 'World History & Civilizations', 'Renaissance, industrial revolutions, and global turning points.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 28, 5.00, 0),
(30, 30, 4, 'Master of Knowledge', 'Economic Foundations', 'Supply, demand, inflation, GDP, and fiscal policy concepts.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 29, 5.00, 0),
(31, 31, 4, 'Master of Knowledge', 'Communication & Rhetoric', 'Precision reading, inference, and structured expression.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 30, 5.00, 0),
(32, 32, 4, 'Master of Knowledge', 'Global Sports & Strategy', 'Records, tournaments, rules, and athletic physiology.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 31, 5.00, 0),
(33, 33, 4, 'Master of Knowledge', 'Cybersecurity & Ethics', 'Encryption basics, misinformation detection, and digital rights.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 32, 5.00, 0),
(34, 34, 4, 'Master of Knowledge', 'Quantitative Mastery', 'Time-speed-distance, ratios, and multi-step problem solving.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 33, 5.00, 0),
(35, 35, 4, 'Master of Knowledge', 'Grand Scholar Trial', 'High-rigor interdisciplinary multiplayer challenge.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 34, 5.00, 0);

-- World 5: India & The World (Stages 36-40, Multiplayer 2-4, Hard)
INSERT IGNORE INTO stages (id, stage_number, world_number, world_name, title, description, mode, difficulty, min_players, max_players, question_count, passing_score_pct, time_per_question_sec, prerequisite_stage_id, reward_tokens, is_upsc_inspired) VALUES
(36, 36, 5, 'India & The World', 'Art, Music & Architecture', 'UNESCO sites, classical dance, literature, and cultural diversity.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 35, 5.00, 0),
(37, 37, 5, 'India & The World', 'Indian Geography & Monsoon', 'Physiography, soils, river basins, and agricultural patterns.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 36, 5.00, 0),
(38, 38, 5, 'India & The World', 'International Organizations', 'UN, G20, BRICS, ASEAN, and India''s global partnerships.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 37, 5.00, 0),
(39, 39, 5, 'India & The World', 'Indian Economy & Development', 'Banking, infrastructure, agriculture, and sustainable growth.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 38, 5.00, 0),
(40, 40, 5, 'India & The World', 'Global Affairs Synthesis', 'Connect geography, economy, and culture on the world stage.', 'multiplayer', 'hard', 2, 4, 5, 60, 30, 39, 5.00, 0);

-- World 6: Future Leaders (Stages 41-50, Multiplayer 2-4, Hard/Expert, Civil Services Inspired)
INSERT IGNORE INTO stages (id, stage_number, world_number, world_name, title, description, mode, difficulty, min_players, max_players, question_count, passing_score_pct, time_per_question_sec, prerequisite_stage_id, reward_tokens, is_upsc_inspired) VALUES
(41, 41, 6, 'Future Leaders', 'Constitutional Foundations', 'Preamble, Fundamental Rights, Duties, and Directive Principles (Educational UPSC Foundation).', 'multiplayer', 'hard', 2, 4, 5, 60, 35, 40, 5.00, 1),
(42, 42, 6, 'Future Leaders', 'Parliament & Federalism', 'Union-State relations, legislative process, and judicial review.', 'multiplayer', 'hard', 2, 4, 5, 60, 35, 41, 5.00, 1),
(43, 43, 6, 'Future Leaders', 'Public Administration (IAS Lens)', 'District administration, Panchayati Raj, and citizen-centric delivery.', 'multiplayer', 'hard', 2, 4, 5, 60, 35, 42, 5.00, 1),
(44, 44, 6, 'Future Leaders', 'Law, Order & Policing (IPS Lens)', 'Community policing, disaster response, and constitutional safeguards.', 'multiplayer', 'hard', 2, 4, 5, 60, 35, 43, 5.00, 1),
(45, 45, 6, 'Future Leaders', 'Diplomacy & Foreign Policy (IFS Lens)', 'Bilateral relations, multilateralism, and cultural diplomacy.', 'multiplayer', 'hard', 2, 4, 5, 60, 35, 44, 5.00, 1),
(46, 46, 6, 'Future Leaders', 'State Governance (RAS Foundation)', 'State executive, local self-government, and regional development.', 'multiplayer', 'expert', 2, 4, 5, 60, 35, 45, 5.00, 1),
(47, 47, 6, 'Future Leaders', 'Ethics & Integrity in Public Life', 'Probity, empathy, impartiality, and conflict-of-interest resolution.', 'multiplayer', 'expert', 2, 4, 5, 60, 35, 46, 5.00, 1),
(48, 48, 6, 'Future Leaders', 'Governance Case Studies', 'Analyze real-world administrative dilemmas and policy trade-offs.', 'multiplayer', 'expert', 2, 4, 5, 60, 40, 47, 5.00, 1),
(49, 49, 6, 'Future Leaders', 'Policy & Economic Stewardship', 'Welfare schemes, accountability, social audit, and fiscal prudence.', 'multiplayer', 'expert', 2, 4, 5, 60, 40, 48, 5.00, 1),
(50, 50, 6, 'Future Leaders', 'Future Leaders Capstone', 'Final leadership synthesis across constitution, ethics, and governance.', 'multiplayer', 'expert', 2, 4, 5, 60, 40, 49, 5.00, 1);
