import { ModuleTabs, type ModuleTab } from "../ui/ModuleTabs";

const TABS: ModuleTab[] = [
  ["/hr", "Overview", "نظرة عامة", true, true],
  ["/hr/employees", "Employees", "الموظفون", false, true],
  ["/hr/leave", "Leave", "الإجازات", false, true],
  ["/hr/expiry", "Documents about to expire", "وثائق قاربت على الانتهاء", false, true],
];

export function HrNav() {
  return <ModuleTabs tabs={TABS} label="hr" />;
}

export interface Expiring { employee_id: number; code: string; name: string; department: string | null; document: string; expires_on: string; days_left: number; severity: "expired" | "critical" | "soon" }
export const DOC_AR: Record<string, string> = { Iqama: "الإقامة", Passport: "جواز السفر", "Health card": "الشهادة الصحية", Contract: "العقد" };
export const sevClass = (s: string) => (s === "expired" ? "bg-red-600 hover:bg-red-600" : s === "critical" ? "bg-orange-500 hover:bg-orange-500" : "bg-amber-500 hover:bg-amber-500");
