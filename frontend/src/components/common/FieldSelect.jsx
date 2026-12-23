import React, { useMemo } from 'react';
import SearchableSelect from './SearchableSelect';
import { useLanguage } from '../../contexts/LanguageContext';
import { cleanParamName, extraParams, paramField } from '../../utils/urlParams';
import { getDimensionLabel } from '../../utils/reportMetrics';

/**
 * A field to group or filter by: the screen's own fields, then every URL
 * parameter found in clicks, and any other name typed by hand.
 *
 * @param {Array<{value: string, label: string}>} fields - the screen's own fields
 * @param {Array<{key: string, clicks: number, example: string}>} params - from useUrlParams()
 * @param {boolean} asParam - always address a parameter as param_<name> (screens
 *        whose own fields are not the report's)
 */
const FieldSelect = ({ value, onChange, fields = [], params = [], asParam = false, placeholder, className = '', defaultOpen = false }) => {
    const { t } = useLanguage();
    const options = useMemo(() => {
        const list = fields.map((f) => ({ ...f, searchText: `${f.label} ${f.value.replace(/^param_/, '')}` }));
        const known = new Set(list.map((f) => f.value));
        (asParam ? params : extraParams(params)).forEach((p) => {
            const id = `param_${p.key}`;
            if (!known.has(id)) list.push({ value: id, label: p.key, sublabel: p.example, searchText: `${p.key} ${p.example}` });
        });
        // A field chosen earlier may be absent from recent clicks.
        if (value && !list.some((f) => f.value === value)) list.push({ value, label: getDimensionLabel(value, t) });
        return list;
    }, [fields, params, value, asParam, t]);
    return (
        <SearchableSelect
            className={className}
            defaultOpen={defaultOpen}
            options={options}
            value={value || ''}
            emptyLabel={value ? '' : placeholder || t('urlParams.pick')}
            searchPlaceholder={t('urlParams.search')}
            noResultsText={t('urlParams.none')}
            createOption={(query) => {
                const name = cleanParamName(query);
                const id = asParam ? `param_${name}` : paramField(name);
                return name && !options.some((o) => o.value === id) ? { value: id, label: t('urlParams.use', { name }) } : null;
            }}
            onChange={(v) => { if (v) onChange(v); }}
        />
    );
};

export default FieldSelect;
