-- ─── 028: choice of the AI that reads order PDFs (off / local Ollama / Gemini / Claude), as in the Wasool app ───
-- The keys (gemini_api_key, ollama_token, anthropic_api_key) live encrypted in company_secrets, not here.
-- ai.model already exists (026); its old default is cleared so each provider falls back to its own default model.
INSERT IGNORE INTO `settings` (`company_id`, `setting_key`, `setting_value`, `value_type`, `group_name`, `label_en`, `label_ar`)
SELECT c.id, s.k, s.v, s.t, s.g, s.en, s.ar FROM `companies` c JOIN (
  SELECT 'ai.provider' AS k, '' AS v, 'string' AS t, 'sales' AS g, 'AI that reads order PDFs: off, ollama (own machine, free), gemini or anthropic' AS en, 'الذكاء الذي يقرأ الطلبيات: مغلق، أو Ollama (جهازنا، مجاني)، أو Gemini، أو Anthropic' AS ar
  UNION ALL SELECT 'ai.url', 'http://127.0.0.1:11434', 'string', 'sales', 'Address of the local AI model (Ollama, or the tunnel to it)', 'عنوان نموذج الذكاء المحلي (Ollama أو النفق إليه)'
  UNION ALL SELECT 'ai.timeout', '240', 'int', 'sales', 'Seconds to wait for the AI to read one order', 'ثوانٍ لانتظار قراءة الطلبية'
) s;
UPDATE `settings` SET `setting_value` = '' WHERE `setting_key` = 'ai.model' AND `setting_value` = 'claude-opus-4-7';
