-- Run once against the dashboard database before enabling IP reporting in the collector.
-- Existing descriptions and AnyDesk details are preserved; unreported addresses remain NULL.
ALTER TABLE public.computers
    ADD COLUMN IF NOT EXISTS ip_address INET;
