import React from 'react';
import { usePage } from '@inertiajs/react';
import { ExternalLink, Sparkles } from 'lucide-react';
import DashboardLayout from '../../Layouts/DashboardLayout';
import { buttonVariants } from '../../components/ui/Button';
import { useTranslation } from '../../hooks/useTranslation';
import type { SharedProps } from '../../types/page';
import { cn } from '../../lib/utils';

interface AioAgentPageProps extends SharedProps {
    /** 外部服務網址；後端只放行 http／https 絕對網址，否則為 null（見 AioAgentController::agentUrl()）。 */
    agentUrl: string | null;
}

/**
 * 專家工具「CBDB AIO Agent」入口頁（docs/CBDB_AIO_AGENT_ENTRY_PLAN.md）。
 * 按鈕以 <a href> 在同一分頁跳轉（D-4），保留中鍵／右鍵另開分頁的能力。
 * 圖示是星芒、配色用主題色（--primary）淡底，不寫死色票（D-16、D-17）。
 */
export default function AioAgentIndex() {
    const { agentUrl } = usePage<AioAgentPageProps>().props;
    const tNav = useTranslation('nav');

    return (
        <DashboardLayout title={tNav('cbdb_aio_agent')}>
            <div className="max-w-2xl rounded-lg border border-border bg-card p-6 shadow-sm">
                <div className="flex items-start gap-4">
                    <span
                        data-testid="aio-agent-icon"
                        className="flex h-12 w-12 shrink-0 items-center justify-center rounded-lg bg-primary/12 text-primary dark:bg-primary/15"
                    >
                        <Sparkles className="h-6 w-6" strokeWidth={2} aria-hidden />
                    </span>
                    <div className="space-y-2">
                        <p>{tNav('aio_agent_intro')}</p>
                        {agentUrl ? (
                            <>
                                <p className="text-sm text-muted-foreground">{tNav('aio_agent_external_notice')}</p>
                                <a href={agentUrl} rel="noopener noreferrer" className={cn(buttonVariants({ variant: 'default' }), 'mt-2')}>
                                    {tNav('aio_agent_open')}
                                    <ExternalLink className="h-4 w-4" aria-hidden />
                                </a>
                            </>
                        ) : (
                            <p role="alert" className="text-sm text-destructive">
                                {tNav('aio_agent_not_configured')}
                            </p>
                        )}
                    </div>
                </div>
            </div>
        </DashboardLayout>
    );
}
