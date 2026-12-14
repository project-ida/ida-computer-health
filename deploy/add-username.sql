-- Add the optional SSH login name to the computer registry.
ALTER TABLE public.computers
    ADD COLUMN IF NOT EXISTS username TEXT;
