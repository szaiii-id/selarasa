export interface OutletSummary {
  id: number;
  code: string;
  name: string;
  timezone: string;
  is_active: boolean;
  is_primary: boolean;
}

export interface OutletDetail extends OutletSummary {
  address: string | null;
  phone: string | null;
  version: number;
  created_at: string | null;
  updated_at: string | null;
}
