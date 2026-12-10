import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, selectClass } from "../../components/inventory/common";
import { FinanceNav, num, today } from "../../components/finance/common";

interface Row { customer_id: number; name: string; phone: string | null; email: string | null; invoices: number; overdue: number; oldest_due: string; days: number; suggested_level: number;
  last: { level: number; channel: string; created_at: string; note: string | null } | null; open_invoices: { id: number; number: string; due_date: string; open_amount: number; overdue_days: number }[] }
const LEVEL: Record<number, [string, string, string]> = { 1: ["Friendly reminder", "تذكير ودي", "bg-sky-600"], 2: ["Firm reminder", "تذكير حازم", "bg-amber-500"], 3: ["Final notice", "إنذار نهائي", "bg-red-600"] };

/** Odoo "follow-up" / SAP dunning: who owes overdue money, the suggested step, a printable letter and the history */
export function FollowUps() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const list = useApi<Row[]>("/ar-followups");
  const [letter, setLetter] = useState<Row | null>(null);
  const [ch, setCh] = useState<Record<number, string>>({});
  const [error, setError] = useState("");
  const log = async (r: Row, level: number) => {
    setError("");
    try { await post("/ar-followups", { customer_id: r.customer_id, level, channel: ch[r.customer_id] ?? "letter" }); toast.success(T("Reminder logged", "تم تسجيل التذكير")); list.reload(); } catch (e: any) { setError(e.message); }
  };

  if (letter) {
    const L = letter.suggested_level;
    return (
      <div className="space-y-4 max-w-3xl mx-auto" dir={isRTL ? "rtl" : "ltr"}>
        <div className="flex gap-2 print:hidden"><Button onClick={() => window.print()}>{T("Print", "طباعة")}</Button><Button variant="outline" onClick={() => setLetter(null)}>{T("Back", "رجوع")}</Button></div>
        <Card className="p-10 space-y-4 text-sm leading-7">
          <p dir="ltr" className="text-end">{today()}</p>
          <p>{T("To", "إلى")}: <b>{letter.name}</b></p>
          <p className="font-bold">{T(LEVEL[L][0], LEVEL[L][1])}</p>
          <p>{L === 1 ? T("We kindly remind you that the following invoices are past their due date:", "نود تذكيركم بلطف بأن الفواتير التالية قد تجاوزت تاريخ استحقاقها:")
            : L === 2 ? T("Despite our earlier reminder, the following invoices remain unpaid. Please settle them within 7 days:", "رغم تذكيرنا السابق ما زالت الفواتير التالية غير مسددة. نرجو سدادها خلال 7 أيام:")
            : T("This is our final notice. Unless the amount below is paid within 3 days, deliveries will be put on hold:", "هذا إنذار نهائي. ما لم يُسدد المبلغ أدناه خلال 3 أيام سيتم إيقاف التوريد:")}</p>
          <table className="w-full border"><thead><tr className="bg-muted"><th className="p-1 text-start">{T("Invoice", "الفاتورة")}</th><th className="p-1 text-start">{T("Due", "الاستحقاق")}</th><th className="p-1 text-start">{T("Days late", "أيام التأخير")}</th><th className="p-1 text-start">{T("Amount", "المبلغ")}</th></tr></thead>
            <tbody>{letter.open_invoices.map((i) => <tr key={i.id} className="border-t"><td className="p-1 font-mono">{i.number}</td><td className="p-1" dir="ltr">{i.due_date}</td><td className="p-1">{i.overdue_days}</td><td className="p-1 font-mono" dir="ltr">{num(i.open_amount)}</td></tr>)}</tbody></table>
          <p className="font-bold">{T("Total overdue", "إجمالي المتأخر")}: <span dir="ltr">{num(letter.overdue)} SAR</span></p>
          <p>{T("If you have already paid, please ignore this letter and send us the transfer reference.", "إذا كنتم قد سددتم بالفعل فنرجو تجاهل هذا الخطاب وإرسال مرجع التحويل.")}</p>
          <p>{T("Finance department", "الإدارة المالية")}</p>
        </Card>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <FinanceNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Customer follow-up", "متابعة تحصيل العملاء")}</h1>
        <p className="text-muted-foreground mt-1">{T("Customers with overdue invoices, oldest first in amount. The suggested step: up to 30 days a friendly reminder, up to 60 a firm one, after that a final notice.", "العملاء الذين لديهم فواتير متأخرة. الخطوة المقترحة: حتى 30 يوماً تذكير ودي، وحتى 60 تذكير حازم، وبعدها إنذار نهائي.")}</p>
      </div>
      <ErrorBox message={list.error || error} />
      {list.data?.map((r) => (
        <Card key={r.customer_id} className="p-5 flex flex-col md:flex-row md:items-center gap-4">
          <div className="flex-1">
            <p className="font-semibold">{r.name} <Badge className={`ms-2 ${LEVEL[r.suggested_level][2]}`}>{T(LEVEL[r.suggested_level][0], LEVEL[r.suggested_level][1])}</Badge></p>
            <p className="text-sm text-muted-foreground"><span dir="ltr">{num(r.overdue)} SAR</span> · {r.invoices} {T("invoices", "فواتير")} · {T("oldest", "الأقدم")} {r.days} {T("days late", "يوم تأخير")}{r.phone ? ` · ${r.phone}` : ""}</p>
            {r.last && <p className="text-xs text-muted-foreground">{T("Last", "آخر تذكير")}: {T(LEVEL[r.last.level][0], LEVEL[r.last.level][1])} · {r.last.channel} · <span dir="ltr">{r.last.created_at}</span></p>}
          </div>
          <div className="flex gap-2 items-center">
            <Button variant="outline" size="sm" onClick={() => setLetter(r)}>{T("Letter", "خطاب")}</Button>
            {can("ar-followups", "create") && <>
              <select aria-label="channel" className={`${selectClass} w-32`} value={ch[r.customer_id] ?? "letter"} onChange={(e) => setCh((s) => ({ ...s, [r.customer_id]: e.target.value }))}>
                {[["letter", "Letter", "خطاب"], ["email", "E-mail", "بريد"], ["phone", "Phone", "هاتف"], ["whatsapp", "WhatsApp", "واتساب"], ["visit", "Visit", "زيارة"]].map(([v, en, ar]) => <option key={v} value={v}>{T(en, ar)}</option>)}
              </select>
              <Button size="sm" onClick={() => log(r, r.suggested_level)}>{T("Log reminder", "تسجيل التذكير")}</Button>
            </>}
          </div>
        </Card>
      ))}
      {list.data && list.data.length === 0 && <p className="text-muted-foreground">{T("No customer is overdue.", "لا يوجد عميل متأخر.")}</p>}
    </div>
  );
}
