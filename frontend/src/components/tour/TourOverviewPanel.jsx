import React, { useState } from 'react';

import AnnouncementList from '../../features/announcements/AnnouncementList';
import { useTourStore } from '../../store/tourStore';
import RichTextEditor from '../DeferredRichTextEditor';
import Icon from '../Icon';
import InlineEditActions from '../InlineEditActions';
import { __ } from '../../i18n';

export default function TourOverviewPanel({ inlineEdit }) {
  const canEdit = useTourStore((state) => state.canEdit);
  const tourDetails = useTourStore((state) => state.tourDetails);
  const [openAccordion, setOpenAccordion] = useState(null);

  return (
    <div className="max-w-3xl mx-auto space-y-8">
      <AnnouncementList />
      <section>
        <h2 className="mb-3 text-2xl font-bold text-slate-800">{__('About this tour')}</h2>
        {inlineEdit.field === 'desc' ? (
          <div className="w-full bg-white rounded-xl shadow-lg border border-indigo-200 mb-6">
            <RichTextEditor
              value={inlineEdit.value}
              onChange={inlineEdit.change}
              minHeight="200px"
              tourId={tourDetails.id}
            />
            <InlineEditActions edit={inlineEdit} />
          </div>
        ) : (
          <div className="mb-6">
            <div
              className="text-base lg:text-lg text-slate-700 leading-relaxed mb-3 rich-text-content"
              dangerouslySetInnerHTML={{ __html: tourDetails.description }}
            />
            {canEdit && (
              <button
                type="button"
                onClick={() => inlineEdit.start('desc', tourDetails.description)}
                className="flex min-h-11 items-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 shadow-sm transition-colors hover:text-indigo-600"
              >
                <Icon name="pen" className="mr-1.5" /> {__('Edit')}
              </button>
            )}
          </div>
        )}

        {tourDetails.content_sections?.length > 0 && (
          <div className="space-y-3 mt-6">
            {tourDetails.content_sections.map((section, index) => (
              <div
                key={section.id || `${section.title}-${index}`}
                className="border border-slate-200 rounded-xl overflow-hidden bg-white"
              >
                <button
                  type="button"
                  aria-expanded={openAccordion === index}
                  onClick={() => setOpenAccordion(
                    openAccordion === index ? null : index,
                  )}
                  className="w-full px-5 py-4 flex justify-between items-center bg-slate-50 hover:bg-slate-100 transition-colors text-left"
                >
                  <span className="font-bold text-slate-800">{section.title}</span>
                  <Icon
                    name="chevron-down"
                    className={`text-slate-600 transition-transform ${openAccordion === index ? 'rotate-180' : ''}`}
                  />
                </button>
                {openAccordion === index && (
                  <div
                    className="p-5 border-t border-slate-100 text-slate-700 leading-relaxed rich-text-content"
                    dangerouslySetInnerHTML={{ __html: section.content }}
                  />
                )}
              </div>
            ))}
          </div>
        )}
      </section>
    </div>
  );
}
