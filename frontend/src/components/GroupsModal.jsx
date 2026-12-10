import React, { useState, useEffect, useMemo } from 'react';
import { X, Plus, Trash2, Edit2, Check, Search } from 'lucide-react';
import axios from 'axios';
import { useLanguage } from '../contexts/LanguageContext';
import { invalidateCache } from '../utils/apiCache';

const API_URL = '/api.php';

const GroupsModal = ({ type, onClose, onGroupCreated }) => {
    const { t } = useLanguage();
    const [groups, setGroups] = useState([]);
    const [loading, setLoading] = useState(true);
    const [newGroupName, setNewGroupName] = useState('');
    // Inline rename: the row's name span swaps for an input while
    // editingId matches; Enter/check saves, Escape cancels.
    const [editingId, setEditingId] = useState(null);
    const [editingName, setEditingName] = useState('');
    const [renaming, setRenaming] = useState(false);
    // Bulk delete: checked group ids + a name/ID filter so hundreds of
    // imported groups can be cleared in one go instead of one by one.
    const [selected, setSelected] = useState(() => new Set());
    const [search, setSearch] = useState('');
    const [bulkDeleting, setBulkDeleting] = useState(false);

    const getEndpoint = () => {
        switch (type) {
            case 'offer': return 'offer_groups';
            case 'landing': return 'landing_groups';
            case 'campaign': return 'campaign_groups';
            case 'domain': return 'domain_groups';
            default: return 'offer_groups';
        }
    };

    const getDeleteEndpoint = () => {
        switch (type) {
            case 'offer': return 'delete_offer_group';
            case 'landing': return 'delete_landing_group';
            case 'campaign': return 'delete_campaign_group';
            case 'domain': return 'delete_domain_group';
            default: return 'delete_offer_group';
        }
    };

    const getRenameEndpoint = () => {
        switch (type) {
            case 'offer': return 'rename_offer_group';
            case 'landing': return 'rename_landing_group';
            case 'campaign': return 'rename_campaign_group';
            case 'domain': return 'rename_domain_group';
            default: return 'rename_offer_group';
        }
    };

    const getTitle = () => {
        switch (type) {
            case 'offer': return t('groupsModal.offerGroups');
            case 'landing': return t('groupsModal.landingGroups');
            case 'campaign': return t('groupsModal.campaignGroups');
            case 'domain': return t('groupsModal.domainGroups');
            default: return t('groupsModal.groups');
        }
    };

    const endpoint = getEndpoint();

    useEffect(() => { fetchGroups(); }, [endpoint]);

    const fetchGroups = async () => {
        setLoading(true);
        try {
            const res = await axios.get(`${API_URL}?action=${endpoint}`);
            if (res.data.status === 'success') {
                const list = res.data.data || [];
                setGroups(list);
                // Drop selections of groups that no longer exist.
                const alive = new Set(list.map(g => g.id));
                setSelected(prev => new Set([...prev].filter(id => alive.has(id))));
            }
        } catch (err) {
            console.error('Error fetching groups:', err);
        } finally { setLoading(false); }
    };

    const handleCreate = async () => {
        if (!newGroupName.trim()) return;
        try {
            const res = await axios.post(`${API_URL}?action=${endpoint}`, { name: newGroupName.trim() });
            if (res.data.status === 'success') {
                const created = { id: res.data.data?.id, name: newGroupName.trim() };
                setNewGroupName('');
                invalidateCache(endpoint);
                fetchGroups();
                // Let the caller (e.g. a "+" button next to a group select) select
                // the new group immediately instead of reopening the dropdown.
                if (onGroupCreated) onGroupCreated(created);
            }
            else alert(res.data.message || t('groupsModal.createError'));
        } catch { alert(t('groupsModal.networkError')); }
    };

    const handleDelete = async (id) => {
        if (!window.confirm(t('groupsModal.deleteConfirm'))) return;
        try {
            await axios.post(`${API_URL}?action=${getDeleteEndpoint()}`, { id });
            invalidateCache(endpoint);
            fetchGroups();
        } catch { alert(t('groupsModal.deleteError')); }
    };

    const filteredGroups = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (!q) return groups;
        return groups.filter(g => String(g.name || '').toLowerCase().includes(q) || String(g.id).includes(q));
    }, [groups, search]);

    const allFilteredSelected = filteredGroups.length > 0 && filteredGroups.every(g => selected.has(g.id));
    const someFilteredSelected = !allFilteredSelected && filteredGroups.some(g => selected.has(g.id));

    const toggleOne = (id) => {
        setSelected(prev => {
            const next = new Set(prev);
            if (next.has(id)) next.delete(id); else next.add(id);
            return next;
        });
    };

    const toggleAllFiltered = () => {
        setSelected(prev => {
            const next = new Set(prev);
            if (allFilteredSelected) filteredGroups.forEach(g => next.delete(g.id));
            else filteredGroups.forEach(g => next.add(g.id));
            return next;
        });
    };

    const handleBulkDelete = async () => {
        const ids = [...selected];
        if (!ids.length || bulkDeleting) return;
        if (!window.confirm(t('groupsModal.bulkDeleteConfirm').replace('{count}', ids.length))) return;
        setBulkDeleting(true);
        try {
            const res = await axios.post(`${API_URL}?action=${getDeleteEndpoint()}`, { ids });
            if (res.data.status === 'success') {
                setSelected(new Set());
                invalidateCache(endpoint);
                fetchGroups();
            } else alert(res.data.message || t('groupsModal.deleteError'));
        } catch { alert(t('groupsModal.deleteError')); }
        finally { setBulkDeleting(false); }
    };

    const startRename = (group) => {
        setEditingId(group.id);
        setEditingName(group.name);
    };

    const cancelRename = () => {
        setEditingId(null);
        setEditingName('');
    };

    const saveRename = async () => {
        const name = editingName.trim();
        if (!name || editingId == null || renaming) return;
        setRenaming(true);
        try {
            const res = await axios.post(`${API_URL}?action=${getRenameEndpoint()}`, { id: editingId, name });
            if (res.data.status === 'success') {
                cancelRename();
                invalidateCache(endpoint);
                fetchGroups();
            }
            else alert(res.data.message || t('groupsModal.renameError'));
        } catch { alert(t('groupsModal.networkError')); }
        finally { setRenaming(false); }
    };

    return (
        <div className="modal-overlay">
            <div className="modal-content" style={{ maxWidth: '480px' }}>
                <div className="modal-header">
                    <h2 className="modal-title">{getTitle()}</h2>
                    <button onClick={() => onClose(false)} className="action-btn">
                        <X className="w-5 h-5" />
                    </button>
                </div>
                <div className="p-4 border-b" style={{ borderColor: 'var(--color-border)' }}>
                    <div className="flex gap-2">
                        <input
                            type="text"
                            value={newGroupName}
                            onChange={(e) => setNewGroupName(e.target.value)}
                            onKeyPress={(e) => e.key === 'Enter' && handleCreate()}
                            placeholder={t('groups.placeholder')}
                            className="form-input text-sm"
                            autoFocus
                        />
                        <button onClick={handleCreate} disabled={!newGroupName.trim()} className="btn btn-primary whitespace-nowrap">
                            <Plus className="w-4 h-4" />{t('groupsModal.add')}
                        </button>
                    </div>
                </div>
                {groups.length > 0 && (
                    <div className="px-6 pt-3 pb-2 border-b flex items-center gap-3" style={{ borderColor: 'var(--color-border)' }}>
                        <input
                            type="checkbox"
                            className="w-4 h-4 cursor-pointer flex-shrink-0"
                            checked={allFilteredSelected}
                            ref={el => { if (el) el.indeterminate = someFilteredSelected; }}
                            onChange={toggleAllFiltered}
                            title={t('groupsModal.selectAll')}
                            aria-label={t('groupsModal.selectAll')}
                        />
                        <div className="relative flex-1">
                            <Search className="w-4 h-4 absolute left-2 top-1/2 -translate-y-1/2 pointer-events-none" style={{ color: 'var(--color-text-muted)' }} />
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder={t('groupsModal.searchPlaceholder')}
                                className="form-input text-sm"
                                style={{ paddingLeft: '2rem' }}
                            />
                        </div>
                    </div>
                )}
                <div className="max-h-80 overflow-y-auto">
                    {loading ? (
                        <div className="p-8 text-center" style={{ color: 'var(--color-text-muted)' }}>{t('groupsModal.loading')}</div>
                    ) : groups.length === 0 ? (
                        <div className="p-8 text-center" style={{ color: 'var(--color-text-muted)' }}>
                            <p>{t('groupsModal.noGroups')}</p>
                            <p className="text-sm mt-1">{t('groupsModal.createFirst')}</p>
                        </div>
                    ) : filteredGroups.length === 0 ? (
                        <div className="p-8 text-center text-sm" style={{ color: 'var(--color-text-muted)' }}>{t('groupsModal.nothingFound')}</div>
                    ) : (
                        <ul className="divide-y" style={{ borderColor: 'var(--color-border)' }}>
                            {filteredGroups.map((group) => (
                                <li key={group.id} className="flex items-center justify-between px-6 py-3 transition" style={{ borderColor: 'var(--color-border)' }}>
                                    {editingId === group.id ? (
                                        <>
                                            <input
                                                type="text"
                                                value={editingName}
                                                onChange={(e) => setEditingName(e.target.value)}
                                                onKeyDown={(e) => {
                                                    if (e.key === 'Enter') { e.preventDefault(); saveRename(); }
                                                    else if (e.key === 'Escape') { e.preventDefault(); cancelRename(); }
                                                }}
                                                className="form-input text-sm flex-1"
                                                autoFocus
                                            />
                                            <div className="flex items-center gap-1 ml-2">
                                                <button onClick={saveRename} disabled={!editingName.trim() || renaming} className="action-btn" title={t('common.save')}>
                                                    <Check className="w-4 h-4" style={{ color: 'var(--color-primary)' }} />
                                                </button>
                                                <button onClick={cancelRename} className="action-btn" title={t('common.cancel')}>
                                                    <X className="w-4 h-4" style={{ color: 'var(--color-text-muted)' }} />
                                                </button>
                                            </div>
                                        </>
                                    ) : (
                                        <>
                                            <div className="flex items-center gap-3 min-w-0">
                                                <input
                                                    type="checkbox"
                                                    className="w-4 h-4 cursor-pointer flex-shrink-0"
                                                    checked={selected.has(group.id)}
                                                    onChange={() => toggleOne(group.id)}
                                                    aria-label={group.name}
                                                />
                                                <span className="text-sm font-medium" style={{ color: 'var(--color-text-primary)' }}>{group.name}</span>
                                                <span className="text-xs" style={{ color: 'var(--color-text-muted)' }}>ID: {group.id}</span>
                                            </div>
                                            <div className="flex items-center gap-1">
                                                <button onClick={() => startRename(group)} className="action-btn" title={t('groupsModal.rename')}>
                                                    <Edit2 className="w-4 h-4" style={{ color: 'var(--color-text-muted)' }} />
                                                </button>
                                                <button onClick={() => handleDelete(group.id)} className="action-btn" title={t('groups.delete')}>
                                                    <Trash2 className="w-4 h-4" style={{ color: 'var(--color-text-muted)' }} />
                                                </button>
                                            </div>
                                        </>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
                <div className="px-6 py-4 border-t flex items-center justify-between gap-2" style={{ borderColor: 'var(--color-border)' }}>
                    {selected.size > 0 ? (
                        <button onClick={handleBulkDelete} disabled={bulkDeleting} className="btn btn-danger whitespace-nowrap">
                            <Trash2 className="w-4 h-4" />
                            {t('groupsModal.deleteSelected').replace('{count}', selected.size)}
                        </button>
                    ) : <span />}
                    <button onClick={() => onClose(false)} className="btn btn-secondary">{t('groupsModal.close')}</button>
                </div>
            </div>
        </div>
    );
};

export default GroupsModal;
