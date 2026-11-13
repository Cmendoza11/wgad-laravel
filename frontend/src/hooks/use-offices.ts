import { useApi } from '@/hooks/use-api';
import { type Office } from '@/types';

/**
 * Active colleges and offices for selects (registration, profile).
 */
export function useOffices() {
    const { data, error, loading } = useApi<{ offices: Office[] }>('/offices');

    return { offices: data?.offices ?? [], error, loading };
}
