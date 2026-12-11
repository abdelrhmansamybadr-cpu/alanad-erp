import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../components/ui/card";
import { Badge } from "../components/ui/badge";
import { Button } from "../components/ui/button";
import { useI18n } from "../context/I18nContext";
import { useApi, put } from "../hooks/useApi";
import { ErrorBox } from "../components/inventory/common";

interface Member { id: number; name: string; email: string; role: string | null; role_ar: string | null; allowed_tabs: string[] | null }
interface Dept { dept: string; tabs: string[]; heads: { id: number; name: string }[]; members: Member[] }
interface Overview { is_admin: boolean; departments: Dept[]; users: { id: number; name: string; email: string }[] }

const DEPT: Record<string, [string, string]> = { accounting: ["Finance", "المالية"], sales: ["Sales", "المبيعات"], procurement: ["Purchasing", "المشتريات"], inventory: ["Store", "المخزن"], production: ["Production", "الإنتاج"], hr: ["HR", "الموارد البشرية"] };
const TAB: Record<string, [string, string]> = {
  "/accounting": ["Overview", "نظرة عامة"], "/accounting/invoices": ["Supplier invoices", "فواتير الموردين"], "/accounting/payments": ["Supplier payments", "مدفوعات الموردين"],
  "/accounting/receipts": ["Customer receipts", "تحصيلات العملاء"], "/accounting/credit-notes": ["Credit notes", "الإشعارات الدائنة"], "/accounting/treasury": ["Banks & cash", "البنوك والنقدية"],
  "/accounting/reconciliation": ["Bank reconciliation", "مطابقة البنك"], "/accounting/petty-cash": ["Petty cash", "العهدة النثرية"], "/accounting/adjustments": ["Refunds & adjustments", "المردودات والتسويات"],
  "/accounting/followups": ["Customer follow-up", "متابعة العملاء"], "/accounting/payroll": ["Payroll", "الرواتب"], "/accounting/assets": ["Fixed assets", "الأصول الثابتة"],
  "/accounting/ledger": ["Journal & accounts", "القيود والحسابات"], "/accounting/account-ledger": ["Account ledger", "دفتر الأستاذ"], "/accounting/recurring": ["Recurring entries", "القيود المتكررة"],
  "/accounting/budgets": ["Budgets", "الموازنات"], "/accounting/statements": ["Statements", "القوائم المالية"], "/accounting/reports": ["Reports", "التقارير"],
  "/accounting/closing": ["Closing & VAT", "الإقفال والضريبة"], "/accounting/opening": ["Opening balances", "الأرصدة الافتتاحية"],
  "/sales": ["Client orders", "طلبات العملاء"], "/sales/inbound": ["Incoming orders", "الطلبيات الواردة"], "/sales/direct": ["Direct sale", "البيع المباشر"], "/sales/clients": ["Client companies", "الشركات العميلة"],
  "/inventory/returns": ["Returns to sellers", "المرتجعات للبائعين"], "/production/queue": ["Client orders to prepare", "طلبيات للتجهيز"], "/sales/intake-setup": ["Order set-up", "إعداد الطلبيات"], "/sales/shipments": ["Shipments", "الشحنات"],
  "/sales/invoices": ["Tax invoices", "الفواتير الضريبية"], "/sales/prices": ["Prices", "الأسعار"], "/sales/recalls": ["Recalls", "الاستدعاء"],
  "/procurement": ["Overview", "نظرة عامة"], "/procurement/requests": ["Purchase requests", "طلبات الشراء"], "/procurement/purchase-orders": ["Purchase orders", "أوامر الشراء"],
  "/procurement/sourcing": ["Purchase lists", "قوائم الشراء"], "/procurement/my-buying": ["My buying", "مشترياتي"], "/procurement/pricing": ["Weekly prices", "أسعار الأسبوع"],
  "/procurement/market": ["Market buying", "الشراء من السوق"], "/procurement/entry-permits": ["Entry permits", "أذونات الدخول"], "/procurement/fleet": ["Fleet & gates", "الأسطول والبوابات"],
  "/procurement/suppliers": ["Suppliers", "الموردون"], "/procurement/prices": ["Supplier prices", "أسعار الموردين"],
  "/inventory": ["Overview", "نظرة عامة"], "/inventory/products": ["Products", "الأصناف"], "/inventory/warehouses": ["Cold rooms", "الثلاجات"], "/inventory/use-first": ["Use first", "يُصرف أولاً"],
  "/inventory/adjustments": ["Adjustments", "التسويات"], "/inventory/movements": ["Movements", "الحركات"], "/inventory/receiving": ["Receiving", "الاستلام"], "/inventory/sorting": ["Sorting", "الفرز"],
  "/production": ["Overview", "نظرة عامة"], "/production/specs": ["Specs", "المواصفات"], "/production/packing": ["Packing", "التعبئة"], "/production/food-safety": ["Food safety", "سلامة الغذاء"], "/production/reports": ["Reports", "التقارير"],
  "/hr": ["Overview", "نظرة عامة"], "/hr/employees": ["Employees", "الموظفون"], "/hr/leave": ["Leave", "الإجازات"], "/hr/expiry": ["Expiring documents", "الوثائق المنتهية"],
};

/** the head of each department chooses, per employee, the tabs he works on; the admin names heads and members */
export function TeamAccess() {
  const { isRTL } = useI18n();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const ov = useApi<Overview>("/team-access");
  const [error, setError] = useState("");
  const [edit, setEdit] = useState<{ dept: string; heads: number[]; members: number[] } | null>(null);
  const go = async (fn: () => Promise<unknown>, ok: string) => { setError(""); try { await fn(); toast.success(ok); ov.reload(); } catch (e: any) { setError(e.message); } };
  const toggle = (d: Dept, m: Member, tab: string) => {
    const cur = m.allowed_tabs ?? d.tabs;
    const next = cur.includes(tab) ? cur.filter((t) => t !== tab) : [...cur, tab];
    go(() => put(`/team-access/${d.dept}/members/${m.id}`, { tabs: next }), T("Saved", "تم الحفظ"));
  };
  const label = (p: string) => (TAB[p] ? (isRTL ? TAB[p][1] : TAB[p][0]) : p);

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-3xl font-bold">{T("My team's tabs", "صلاحيات فريقي")}</h1>
        <p className="text-muted-foreground mt-1">{T("Tick the tabs each employee works on in your department. An employee you never set sees everything his role allows. The system also refuses any change through a tab you switched off.", "اختر لكل موظف في قسمك التبويبات التي يعمل عليها. الموظف الذي لم تحدد له شيئاً يرى كل ما يسمح به دوره. والنظام يرفض أي تعديل من تبويب أغلقته عنه.")}</p>
      </div>
      <ErrorBox message={ov.error || error} />
      {ov.data?.departments.map((d) => (
        <Card key={d.dept} className="p-6 space-y-4">
          <div className="flex flex-wrap items-center gap-3">
            <h2 className="text-xl font-semibold">{isRTL ? DEPT[d.dept]?.[1] : DEPT[d.dept]?.[0]}</h2>
            <span className="text-sm text-muted-foreground">{T("Head", "الرئيس")}: {d.heads.map((h) => h.name).join("، ") || "—"}</span>
            {ov.data!.is_admin && <Button size="sm" variant="outline" onClick={() => setEdit({ dept: d.dept, heads: d.heads.map((h) => h.id), members: d.members.map((m) => m.id) })}>{T("Head and members", "الرئيس والأعضاء")}</Button>}
          </div>
          {edit?.dept === d.dept && (
            <div className="border rounded-lg p-4 space-y-3 bg-muted/30">
              <div className="grid md:grid-cols-2 gap-4 max-h-72 overflow-y-auto">
                {(["heads", "members"] as const).map((k) => (
                  <div key={k}>
                    <p className="font-medium text-sm mb-1">{k === "heads" ? T("Head(s)", "الرئيس") : T("Members", "الأعضاء")}</p>
                    {ov.data!.users.map((x) => (
                      <label key={x.id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={edit[k].includes(x.id)} onChange={() => setEdit((s) => s && { ...s, [k]: s[k].includes(x.id) ? s[k].filter((i) => i !== x.id) : [...s[k], x.id] })} />{x.name} <span className="text-xs text-muted-foreground" dir="ltr">{x.email}</span></label>
                    ))}
                  </div>
                ))}
              </div>
              <div className="flex gap-2"><Button size="sm" onClick={() => go(() => put(`/team-access/${d.dept}/people`, { heads: edit.heads, members: edit.members }).then(() => setEdit(null)), T("Saved", "تم الحفظ"))}>{T("Save", "حفظ")}</Button><Button size="sm" variant="ghost" onClick={() => setEdit(null)}>{T("Cancel", "إلغاء")}</Button></div>
            </div>
          )}
          {d.members.length === 0 && <p className="text-sm text-muted-foreground">{T("No members yet: the admin adds them.", "لا يوجد أعضاء بعد: يضيفهم مدير النظام.")}</p>}
          {d.members.map((m) => (
            <div key={m.id} className="border rounded-lg p-3">
              <div className="flex flex-wrap items-center gap-2 mb-2">
                <span className="font-medium">{m.name}</span><span className="text-xs text-muted-foreground">{isRTL ? m.role_ar ?? m.role : m.role}</span>
                {m.allowed_tabs === null ? <Badge variant="outline">{T("all his role allows", "كل ما يسمح به دوره")}</Badge> : <Badge className="bg-amber-500 hover:bg-amber-500">{m.allowed_tabs.length} {T("tabs", "تبويب")}</Badge>}
                {m.allowed_tabs !== null && <Button size="sm" variant="ghost" onClick={() => go(() => put(`/team-access/${d.dept}/members/${m.id}`, { tabs: null }), T("Back to all", "عاد للكل"))}>{T("Allow all", "السماح بالكل")}</Button>}
              </div>
              <div className="flex flex-wrap gap-2">
                {d.tabs.map((t) => {
                  const on = m.allowed_tabs === null || m.allowed_tabs.includes(t);
                  return <button key={t} onClick={() => toggle(d, m, t)} className={`px-2 py-1 rounded-md text-xs border ${on ? "bg-primary text-primary-foreground border-primary" : "bg-background text-muted-foreground"}`}>{on ? "✓ " : ""}{label(t)}</button>;
                })}
              </div>
            </div>
          ))}
        </Card>
      ))}
    </div>
  );
}
