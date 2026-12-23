import { useQuery } from "@tanstack/react-query";
import { settingsApi } from "@/services/api/settings.api";

export function usePublicSettings() {
  return useQuery({
    queryKey: ["settings", "public"],
    queryFn: settingsApi.getPublic,
    staleTime: 10 * 60 * 1000,
  });
}
