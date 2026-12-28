import React, { useEffect, useRef, useState } from 'react';
import { EditorContent, useEditor, useEditorState } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import { apiGet } from '../api/client';
import { findMentionQuery } from '../utils/mentions';
import Icon from './Icon';
import { __, sprintf } from '../i18n';

const MenuBar = ({ editor }) => {
    const editorState = useEditorState({
        editor,
        selector: ({ editor: currentEditor }) => ({
            isBold: currentEditor?.isActive('bold') ?? false,
            isBulletList: currentEditor?.isActive('bulletList') ?? false,
            isItalic: currentEditor?.isActive('italic') ?? false,
            isLink: currentEditor?.isActive('link') ?? false,
            isOrderedList: currentEditor?.isActive('orderedList') ?? false,
        }),
    });

    if (!editor) return null;
    return (
        <div className="flex flex-wrap gap-1 p-2 bg-slate-100 border-b border-slate-200 rounded-t-lg items-center">
            <button type="button" onClick={() => editor.chain().focus().toggleBold().run()} className={`w-11 h-11 rounded-lg flex items-center justify-center transition-colors ${editorState.isBold ? 'bg-indigo-200 text-indigo-800' : 'text-slate-700 hover:bg-slate-200'}`} title={__('Bold')} aria-label={__('Bold')} aria-pressed={editorState.isBold}><Icon name="bold" /></button>
            <button type="button" onClick={() => editor.chain().focus().toggleItalic().run()} className={`w-11 h-11 rounded-lg flex items-center justify-center transition-colors ${editorState.isItalic ? 'bg-indigo-200 text-indigo-800' : 'text-slate-700 hover:bg-slate-200'}`} title={__('Italic')} aria-label={__('Italic')} aria-pressed={editorState.isItalic}><Icon name="italic" /></button>
            <div className="hidden h-5 w-px bg-slate-300 mx-1 sm:block"></div>
            <button type="button" onClick={() => editor.chain().focus().toggleBulletList().run()} className={`w-11 h-11 rounded-lg flex items-center justify-center transition-colors ${editorState.isBulletList ? 'bg-indigo-200 text-indigo-800' : 'text-slate-700 hover:bg-slate-200'}`} title={__('List')} aria-label={__('List')} aria-pressed={editorState.isBulletList}><Icon name="list-ul" /></button>
            <button type="button" onClick={() => editor.chain().focus().toggleOrderedList().run()} className={`w-11 h-11 rounded-lg flex items-center justify-center transition-colors ${editorState.isOrderedList ? 'bg-indigo-200 text-indigo-800' : 'text-slate-700 hover:bg-slate-200'}`} title={__('Numbered list')} aria-label={__('Numbered list')} aria-pressed={editorState.isOrderedList}><Icon name="list-ol" /></button>
            <div className="hidden h-5 w-px bg-slate-300 mx-1 sm:block"></div>
            <button type="button" onClick={() => {
                const previousUrl = editor.getAttributes('link').href;
                const url = window.prompt(__('Address of the page to link to'), previousUrl || '');
                if (url === null) return; // cancelled
                if (url === '') { editor.chain().focus().extendMarkRange('link').unsetLink().run(); return; }
                editor.chain().focus().extendMarkRange('link').setLink({ href: url }).run();
            }} className={`w-11 h-11 rounded-lg flex items-center justify-center transition-colors ${editorState.isLink ? 'bg-indigo-200 text-indigo-800' : 'text-slate-700 hover:bg-slate-200'}`} title={__('Link')} aria-label={__('Link')} aria-pressed={editorState.isLink}><Icon name="link" /></button>
        </div>
    );
};

export default function RichTextEditor({ value, onChange, minHeight = '100px', enableMentions = true, label = __('Text'), tourId }) {
    const [mentionQuery, setMentionQuery] = useState(null);
    const [mentionResults, setMentionResults] = useState([]);
    const [mentionIndex, setMentionIndex] = useState(0);
    const [mentionPosition, setMentionPosition] = useState(null);
    const mentionRangeRef = useRef(null);
    const mentionResultsRef = useRef([]);
    const mentionIndexRef = useRef(0);

    useEffect(() => {
        mentionResultsRef.current = mentionResults;
    }, [mentionResults]);

    useEffect(() => {
        mentionIndexRef.current = mentionIndex;
    }, [mentionIndex]);

    useEffect(() => {
        // Results of what was typed before must not be inserted with Enter.
        setMentionResults([]);
        if (!enableMentions || mentionQuery === null) return;

        let isCurrent = true;
        const timer = setTimeout(async () => {
            try {
                const params = new URLSearchParams({ q: mentionQuery });
                if (tourId) params.set('tour_id', tourId);
                const res = await apiGet(`users/search?${params.toString()}`);
                if (!isCurrent) return;
                setMentionResults(res || []);
                setMentionIndex(0);
            } catch (e) {}
        }, 250);

        return () => {
            isCurrent = false;
            clearTimeout(timer);
        };
    }, [enableMentions, mentionQuery, tourId]);

    const closeMentionMenu = () => {
        mentionRangeRef.current = null;
        setMentionQuery(null);
        setMentionResults([]);
        setMentionPosition(null);
    };

    const updateMentionState = (editorInstance) => {
        if (
            !enableMentions
            || !editorInstance
            || editorInstance.isDestroyed
            || !editorInstance.schema
            || !editorInstance.state
            || !editorInstance.view
        ) return;

        const { state, view } = editorInstance;
        const { selection } = state;
        if (!selection.empty) {
            closeMentionMenu();
            return;
        }

        const to = selection.from;
        const from = Math.max(0, to - 80);
        const textBeforeCursor = state.doc.textBetween(from, to, '\n', '\n');
        const match = findMentionQuery(textBeforeCursor);

        if (!match) {
            closeMentionMenu();
            return;
        }

        const mentionFrom = to - match.fromOffset;
        const coords = view.coordsAtPos(mentionFrom);
        mentionRangeRef.current = { from: mentionFrom, to };
        setMentionQuery(match.query);
        setMentionPosition({ top: coords.bottom + 8, left: coords.left });
    };

    const insertMention = (editorInstance, username) => {
        const range = mentionRangeRef.current;
        if (!editorInstance || !range) return;

        editorInstance
            .chain()
            .focus()
            .deleteRange(range)
            .insertContent(`@${username} `)
            .run();

        closeMentionMenu();
    };

    const editor = useEditor({
        immediatelyRender: false,
        shouldRerenderOnTransaction: false,
        extensions: [
            StarterKit.configure({
                link: {
                    openOnClick: false,
                    HTMLAttributes: { target: '_blank', rel: 'noopener noreferrer' },
                },
            }),
        ],
        content: value,
        editorProps: {
            attributes: { 'aria-label': label, 'aria-multiline': 'true', role: 'textbox' },
            handleKeyDown: (view, event) => {
                const results = mentionResultsRef.current;
                if (!enableMentions || results.length === 0) return false;

                if (event.key === 'ArrowDown') {
                    event.preventDefault();
                    setMentionIndex(prev => (prev + 1) % results.length);
                    return true;
                }

                if (event.key === 'ArrowUp') {
                    event.preventDefault();
                    setMentionIndex(prev => (prev - 1 + results.length) % results.length);
                    return true;
                }

                if (event.key === 'Enter') {
                    event.preventDefault();
                    insertMention(editor, results[mentionIndexRef.current]?.username);
                    return true;
                }

                if (event.key === 'Escape') {
                    closeMentionMenu();
                    return true;
                }

                return false;
            }
        },
        onUpdate: ({ editor: currentEditor }) => {
            if (currentEditor.isDestroyed || !currentEditor.schema) return;
            onChange(currentEditor.getHTML());
            updateMentionState(currentEditor);
        },
        onSelectionUpdate: ({ editor: currentEditor }) => updateMentionState(currentEditor),
        onBlur: () => setTimeout(closeMentionMenu, 150),
    });

    useEffect(() => {
        if (
            editor
            && !editor.isDestroyed
            && editor.schema
            && value !== editor.getHTML()
        ) {
            editor.chain()
                // Undo must not bring back what the editor showed before, such as another text.
                .setMeta('addToHistory', false)
                .setContent(value || '', { emitUpdate: false })
                .run();
        }
    }, [value, editor]);

    const activeEditor = (
        editor
        && !editor.isDestroyed
        && editor.schema
    ) ? editor : null;

    return (
        <div className="border border-slate-200 rounded-lg overflow-hidden bg-slate-50 focus-within:bg-white focus-within:ring-2 focus-within:ring-indigo-500 focus-within:border-indigo-500 transition-all flex flex-col">
            <MenuBar editor={activeEditor} />
            <div className="p-3 text-base text-slate-800 cursor-text flex-1 overflow-y-auto custom-scrollbar" style={{ minHeight }}>
                <EditorContent editor={activeEditor} />
            </div>
            <div className="sr-only" aria-live="polite">
                {mentionResults.length > 0 ? sprintf(__('%1$s, %2$d of %3$d. Press Enter to mention.'), mentionResults[mentionIndex]?.name, mentionIndex + 1, mentionResults.length) : ''}
            </div>
            {mentionResults.length > 0 && mentionPosition && (
                <div
                    role="listbox"
                    aria-label={__('People to mention')}
                    className="fixed z-[1000006] bg-white border border-slate-200 rounded-xl shadow-2xl w-64 max-h-56 overflow-y-auto pointer-events-auto"
                    style={{ top: mentionPosition.top, left: mentionPosition.left }}
                >
                    {mentionResults.map((u, i) => (
                        <div
                            key={u.id}
                            role="option"
                            aria-selected={i === mentionIndex}
                            ref={i === mentionIndex ? (element) => element?.scrollIntoView({ block: 'nearest' }) : undefined}
                            className={`min-h-11 px-3 py-2 flex items-center gap-3 cursor-pointer transition-colors ${i === mentionIndex ? 'bg-indigo-50 border-l-2 border-indigo-600' : 'hover:bg-slate-50 border-l-2 border-transparent'}`}
                            onMouseDown={(e) => {
                                e.preventDefault();
                                insertMention(editor, u.username);
                            }}
                        >
                            {u.special === 'all_participants' || !u.avatar ? (
                                <div className="flex w-7 h-7 shrink-0 items-center justify-center rounded-full border border-indigo-100 bg-indigo-50 text-indigo-600">
                                    <Icon name="users" className="text-xs" />
                                </div>
                            ) : (
                                <img src={u.avatar} className="w-7 h-7 rounded-full border border-slate-200 object-cover shrink-0" alt="" />
                            )}
                            <div className="flex flex-col overflow-hidden">
                                <span className="text-sm font-bold text-slate-800 leading-tight truncate">{u.name}</span>
                                <span className="text-xs text-slate-600 truncate">@{u.username}</span>
                            </div>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
