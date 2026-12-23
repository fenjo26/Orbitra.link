import React, { useState } from 'react';
import { Link2, Plus, X } from 'lucide-react';
import FieldSelect from './FieldSelect';
import { useLanguage } from '../../contexts/LanguageContext';
import { useUrlParams } from '../../utils/urlParams';
import { getDimensionLabel } from '../../utils/reportMetrics';

/**
 * Conditions on URL parameters: value = [{ field: 'param_x', operator: 'equals', value: 'y' }],
 * the shape Trends, Compare, Cohort and Insights take.
 */
const ParamFilter = ({ value = [], onChange }) => {
    const { t } = useLanguage();
    const params = useUrlParams();
    const [open, setOpen] = useState(false);
    const [field, setField] = useState('');
    const [text, setText] = useState('');
    const example = params.find((p) => `param_${p.key}` === field)?.example;
    const add = () => {
        if (!field || !text.trim()) return;
        onChange([...value, { field, operator: 'equals', value: text.trim() }]);
        setField('');
        setText('');
        setOpen(false);
    };
    return (
        <div className="flex flex-wrap items-center gap-2">
            {value.map((f, i) => (
                <span key={`${f.field}-${i}`} className="inline-flex items-center gap-1.5 text-xs px-2.5 py-1.5 rounded-lg" style={{ background: 'var(--color-primary-light)', color: 'var(--color-primary)' }}>
                    {getDimensionLabel(f.field, t)} = {f.value}
                    <button type="button" aria-label={t('common.delete')} onClick={() => onChange(value.filter((_, j) => j !== i))}><X className="w-3.5 h-3.5" /></button>
                </span>
            ))}
            {open ? (
                <span className="flex flex-wrap items-center gap-2">
                    <span style={{ width: 200 }}><FieldSelect asParam defaultOpen value={field} onChange={setField} params={params} /></span>
                    <input
                        className="form-input text-sm" style={{ width: 160, padding: '7px 12px' }} value={text} aria-label={t('trends.value')}
                        placeholder={example || t('trends.value')} onChange={(e) => setText(e.target.value)} onKeyDown={(e) => { if (e.key === 'Enter') add(); }}
                    />
                    <button type="button" className="btn btn-primary btn-sm" disabled={!field || !text.trim()} onClick={add}><Plus className="w-4 h-4" />{t('trends.add')}</button>
                    <button type="button" className="btn btn-secondary btn-sm" onClick={() => setOpen(false)}>{t('trends.cancel')}</button>
                </span>
            ) : (
                <button type="button" className="btn btn-secondary btn-sm" onClick={() => setOpen(true)}><Link2 className="w-4 h-4" />{t('urlParams.filter')}</button>
            )}
        </div>
    );
};

export default ParamFilter;
