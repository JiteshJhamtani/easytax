<style>
        /* ── PREMIUM RECENT ACTIVITY TABLE (Restored) ── */
        .modern-table th {
            font-size: 0.75rem; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; color: #7a8799; padding-top: 1rem; padding-bottom: 1rem;
        }
        .modern-table td { border-bottom: 1px solid #e8ecf0; padding-top: 1.25rem; padding-bottom: 1.25rem; color: #4a5568; }
        .modern-table tbody tr:hover { background-color: #f8fafc; }
        .modern-table tbody tr:last-child td { border-bottom: none; }

        .premium-badge { font-size: 0.75rem; font-weight: 700; padding: 0.35rem 0.75rem; border-radius: 6px; display: inline-block; }
        .premium-badge-success { background: #EDF7F4; color: #1E9C5D; }
        .premium-badge-warning { background: #FEF3C7; color: #D97706; }
        .premium-badge-danger  { background: #FEE2E2; color: #DC2626; }
        .premium-badge-primary { background: #E0E7FF; color: #4338CA; }

        .btn-premium-view {
            font-size: 0.8rem; font-weight: 700; color: #1E9C5D; background: #ffffff;
            border: 1.5px solid #e8ecf0; padding: 0.4rem 0.85rem; border-radius: 8px;
            text-decoration: none; transition: all 0.2s ease; display: inline-flex; align-items: center;
        }
        .btn-premium-view:hover {
            background: #1E9C5D; color: #ffffff; border-color: #1E9C5D;
            text-decoration: none; transform: translateY(-1px); box-shadow: 0 4px 12px rgba(30, 156, 93, 0.15);
        }

        /* ── 1. KPI SECTION STYLES ── */
        .kpi-section-wrapper {
            background-color: #EDF7F4;
            border-radius: 16px;
            padding: 1.75rem 2rem 2rem;
            margin-bottom: 2rem;
        }
        .kpi-section-title {
            font-size: 1.15rem;
            font-weight: 800;
            color: #157a48;
            margin-bottom: 1.25rem;
        }
        .kpi-card {
            background: #ffffff;
            border-radius: 12px;
            padding: 1.5rem;
            height: 100%;
            display: flex;
            flex-direction: column;
            box-shadow: 0 4px 12px rgba(0,0,0,0.03);
            transition: transform 0.2s ease, box-shadow 0.2s ease;
        }
        .kpi-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 8px 24px rgba(0,0,0,0.06);
        }
        .kpi-icon {
            width: 48px;
            height: 48px;
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 1rem;
        }
        .kpi-icon-green-soft { background: #e6f4ea; color: #1E9C5D; }
        .kpi-icon svg { width: 24px; height: 24px; }
        .kpi-label {
            font-size: 0.75rem; font-weight: 700; color: #7a8799;
            text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 0.4rem;
        }
        .kpi-value { font-size: 1.8rem; font-weight: 800; line-height: 1; color: #2E3D4E; }  

        </style>