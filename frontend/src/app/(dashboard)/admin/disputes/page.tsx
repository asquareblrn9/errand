"use client";

import { useState } from "react";
import { useQuery } from "@tanstack/react-query";
import { Badge } from "@/components/ui/badge";
import { AdminDataTable, badgeVariant, type BadgeVariant } from "@/components/shared/AdminDataTable";
import { AdminBreadcrumb } from "@/components/shared/AdminBreadcrumb";
import api from "@/lib/api";
import type { ApiResponse } from "@/types/api";

interface DisputeRow {
  id: string;
  reason: string;
  raiser?: { name: string } | null;
  errander?: { name: string } | null;
  status: string;
  resolution_note: string | null;
  created_at: string;
}

const STATUS_COLORS: Record<string, BadgeVariant> = {
  dispute_opened: "destructive", under_review: "warning", admin_decision: "default",
  full_refund: "secondary", partial_refund: "secondary", funds_released: "success", completed: "success",
};

export default function AdminDisputesPage() {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState("");

  const { data, isLoading, error } = useQuery({
    queryKey: ["admin", "disputes", page, status],
    queryFn: async () => {
      const params = new URLSearchParams({ per_page: "20", page: String(page) });
      if (status) params.set("status", status);
      const res = await api.get<ApiResponse<DisputeRow[]>>(`/admin/disputes?${params}`);
      return { rows: res.data.data, meta: res.data.meta };
    },
  });

  const disputes = data?.rows ?? [];

  return (
    <div className="max-w-6xl space-y-4">
      <AdminBreadcrumb items={[{ label: "Jobs" }, { label: "Disputes" }]} />
      <AdminDataTable
        title="Disputes"
        description="All dispute cases across the platform"
        columns={[
          { key: "reason", label: "Reason", render: (v: string) => <span className="font-medium">{v?.slice(0, 40)}{v?.length > 40 ? "..." : ""}</span> },
          { key: "raiser", label: "Requester", render: (_: unknown, row: DisputeRow) => row.raiser?.name ?? "—" },
          { key: "errander", label: "Errander", render: (_: unknown, row: DisputeRow) => row.errander?.name ?? "—" },
          { key: "status", label: "Status", render: (v: string) => <Badge variant={badgeVariant(STATUS_COLORS, v)}>{v?.replace(/_/g, " ")}</Badge> },
          { key: "resolution_note", label: "Resolution", render: (v: string) => v ? <span className="text-xs">{v?.slice(0, 50)}...</span> : "—" },
          { key: "created_at", label: "Opened", render: (v: string) => new Date(v).toLocaleDateString() },
        ]}
        meta={data?.meta} onPageChange={setPage}
        data={disputes} isLoading={isLoading} error={error as Error | null}
        searchValue="" onSearchChange={() => {}}
        emptyMessage="No disputes found"
        statusFilter={
          <select value={status} onChange={(e) => { setStatus(e.target.value); setPage(1); }}
            className="h-10 rounded-xl border border-input bg-transparent px-3 py-2 text-sm">
            <option value="">All</option>
            {Object.keys(STATUS_COLORS).map((s) => (
              <option key={s} value={s}>{s.replace(/_/g, " ")}</option>
            ))}
          </select>
        }
      />
    </div>
  );
}
