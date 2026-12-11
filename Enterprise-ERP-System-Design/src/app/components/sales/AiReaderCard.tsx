import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../ui/card";
import { Badge } from "../ui/badge";
import { Button } from "../ui/button";
import { Input } from "../ui/input";
import { put } from "../../hooks/useApi";
import { Field, selectClass } from "../inventory/common";

export type AiView = { provider: "off" | "ollama" | "gemini" | "anthropic"; model: string; url: string; timeout: number; key_set: boolean; gemini_key_set: boolean; ollama_token_set: boolean; sdk_installed: boolean; ready: boolean };
type TestResult = { ok: boolean; provider: string; model: string; seconds: number; message: string };

/** which AI reads the order PDFs: off, a free model on our own machine (Ollama), Gemini, or Claude; with a test button */
export function AiReaderCard({ ai, T, reload, onError }: { ai: AiView; T: (en: string, ar: string) => string; reload: () => void; onError: (m: string) => void }) {
  const [f, setF] = useState<Record<string, string>>({ provider: ai.provider, model: ai.model, url: ai.url, timeout: String(ai.timeout) });
  const [test, setTest] = useState<TestResult | null>(null);
  const [busy, setBusy] = useState(false);
  const p = f.provider;
  const set = (k: string, v: string) => setF({ ...f, [k]: v });
  const save = async () => {
    onError(""); setBusy(true);
    try {
      const body: Record<string, unknown> = { provider: p, model: f.model, timeout: Number(f.timeout) };
      if (p === "ollama") { body.url = f.url; if (f.ollama_token !== undefined) body.ollama_token = f.ollama_token; }
      if (p === "gemini" && f.gemini_key) body.gemini_key = f.gemini_key;
      if (p === "anthropic" && f.api_key) body.api_key = f.api_key;
      await put("/intake-setup/ai", body);
      toast.success(T("Saved", "تم الحفظ"));
      setF({ ...f, gemini_key: "", api_key: "", ollama_token: undefined as unknown as string });
      reload();
    } catch (e: any) { onError(e.message); } finally { setBusy(false); }
  };
  const runTest = async () => { setBusy(true); setTest(null); try { setTest(await put<TestResult>("/intake-setup/ai-test", {})); } catch (e: any) { onError(e.message); } finally { setBusy(false); } };
  const defaults: Record<string, string> = { ollama: "llama3.1:latest", gemini: "gemini-3.1-flash-lite", anthropic: "claude-opus-4-7" };

  return (
    <Card className="p-6 space-y-3">
      <h2 className="text-lg font-semibold">{T("AI reader for the PDFs", "قارئ الذكاء الاصطناعي للملفات")} {ai.ready ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("ready", "جاهز")}</Badge> : <Badge variant="outline">{T("not ready", "غير جاهز")}</Badge>}</h2>
      <p className="text-sm text-muted-foreground">{T("The AI fills the order lines; a person always checks them before anything is used. Without it, only PDFs that carry text are guessed.", "الذكاء يملأ بنود الطلبية، والموظف يراجعها دائماً قبل استخدامها. وبدونه تُخمَّن فقط الملفات التي تحتوي نصاً.")}</p>
      <Field id="ai_p" label={T("Who reads the orders", "من يقرأ الطلبيات")}>
        <select id="ai_p" className={selectClass} value={p} onChange={(e) => setF({ ...f, provider: e.target.value, model: e.target.value === ai.provider ? ai.model : (defaults[e.target.value] ?? "") })}>
          <option value="off">{T("Off (text guess only)", "مغلق (تخمين من النص فقط)")}</option>
          <option value="ollama">{T("Ollama on our own machine (free, private)", "Ollama على جهازنا (مجاني، خاص)")}</option>
          <option value="gemini">{T("Google Gemini (free tier, reads scanned PDFs)", "Google Gemini (مجاني بحد يومي، يقرأ الملفات المصوّرة)")}</option>
          <option value="anthropic">{T("Anthropic Claude (paid)", "Anthropic Claude (مدفوع)")}</option>
        </select>
      </Field>
      {p === "ollama" && <>
        <p className="text-xs text-muted-foreground">{T("The machine must stay on. The server reaches it through a secured tunnel address. A local model reads PDFs that carry text; scanned PDFs need Gemini.", "يجب أن يبقى الجهاز شغّالاً، والسيرفر يصل إليه عبر عنوان نفق آمن. النموذج المحلي يقرأ الملفات التي فيها نص؛ الملفات المصوّرة تحتاج Gemini.")}</p>
        <Field id="ai_u" label={T("Model address", "عنوان النموذج")}><Input id="ai_u" dir="ltr" placeholder="https://…" value={f.url ?? ""} onChange={(e) => set("url", e.target.value)} /></Field>
        <Field id="ai_t" label={ai.ollama_token_set ? T("Tunnel token (leave empty to keep)", "رمز النفق (اتركه فارغاً للإبقاء)") : T("Tunnel token", "رمز النفق")}><Input id="ai_t" type="password" autoComplete="off" dir="ltr" value={f.ollama_token ?? ""} onChange={(e) => set("ollama_token", e.target.value)} /></Field>
      </>}
      {p === "gemini" && <Field id="ai_g" label={ai.gemini_key_set ? T("Gemini key (leave empty to keep)", "مفتاح Gemini (اتركه فارغاً للإبقاء)") : T("Gemini key (free, from aistudio.google.com)", "مفتاح Gemini (مجاني من aistudio.google.com)")}><Input id="ai_g" type="password" autoComplete="off" dir="ltr" value={f.gemini_key ?? ""} onChange={(e) => set("gemini_key", e.target.value)} /></Field>}
      {p === "anthropic" && <>
        <p className="text-xs text-muted-foreground">{T("Library on the server", "المكتبة على الخادم")}: {ai.sdk_installed ? T("installed", "مثبتة") : T("not installed", "غير مثبتة")}</p>
        <Field id="ai_k" label={ai.key_set ? T("Anthropic key (leave empty to keep)", "مفتاح Anthropic (اتركه فارغاً للإبقاء)") : T("Anthropic API key", "مفتاح Anthropic API")}><Input id="ai_k" type="password" autoComplete="off" dir="ltr" placeholder="sk-ant-…" value={f.api_key ?? ""} onChange={(e) => set("api_key", e.target.value)} /></Field>
      </>}
      {p !== "off" && <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
        <Field id="ai_m" label={T("Model", "النموذج")}><Input id="ai_m" dir="ltr" value={f.model ?? ""} onChange={(e) => set("model", e.target.value)} /></Field>
        <Field id="ai_to" label={T("Wait up to (seconds)", "أقصى انتظار (ثانية)")}><Input id="ai_to" type="number" dir="ltr" value={f.timeout ?? ""} onChange={(e) => set("timeout", e.target.value)} /></Field>
      </div>}
      <div className="flex gap-2">
        <Button disabled={busy} onClick={save}>{T("Save", "حفظ")}</Button>
        {ai.provider !== "off" && <Button variant="outline" disabled={busy} onClick={runTest}>{busy ? T("Working…", "جارٍ…") : T("Test the AI", "اختبار الذكاء")}</Button>}
      </div>
      {test && <p className={`text-sm ${test.ok ? "text-emerald-700" : "text-red-600"}`} dir="auto">{test.ok ? "✓ " : "✗ "}{test.message} · {test.provider} <span dir="ltr">{test.model}</span> · {test.seconds}s</p>}
      <p className="text-xs text-muted-foreground">{T("Keys and tokens are stored encrypted and never shown again.", "تُحفظ المفاتيح والرموز مشفّرة ولا تُعرض مرة أخرى.")}</p>
    </Card>
  );
}
