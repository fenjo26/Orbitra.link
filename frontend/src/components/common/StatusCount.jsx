import { COLOR_COLUMN_KEYS, readableOn, useCardBg, useStatusColorResolver } from '../../utils/conversionTypesStore';

// A count in a conversion-status column (Sales, Leads, Rejected, Trash,
// Registrations, Deposits) printed in that status's colour — the same colour
// as the dot in the column header: the user's own pick (click the dot), else
// Settings → Conversion Types. Among a wall of numbers the approves have to
// stand out the way Conversions (always green) does. Zero stays plain: a
// coloured 0 reads as a signal where there is none. The colour is nudged for
// contrast on light themes (readableOn).
const StatusCount = ({ metricId, value }) => {
    const resolve = useStatusColorResolver();
    const bg = useCardBg();
    const num = Number(value) || 0;
    if (num <= 0) return '0';
    const { color } = resolve(COLOR_COLUMN_KEYS[metricId]);
    return (
        <span className="font-semibold" style={{ color: readableOn(color, bg) }}>
            {num.toLocaleString()}
        </span>
    );
};

export default StatusCount;
