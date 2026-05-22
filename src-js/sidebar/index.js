/**
 * Editorial Assistant — block editor sidebar.
 *
 * Hosts three panels:
 *   - Headlines (carried over from iteration 1)
 *   - Internal links
 *   - Chat
 *
 * Each panel manages its own state. The sidebar itself is just a container.
 */

import { registerPlugin } from '@wordpress/plugins';
import { PluginSidebar, PluginSidebarMoreMenuItem } from '@wordpress/edit-post';
import { Panel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

import HeadlinePanel from './HeadlinePanel';
import LinksPanel from './linking/LinksPanel';
import ChatPanel from './chat/ChatPanel';

const icon = 'edit';

registerPlugin( 'editorial-assistant', {
	render: () => (
		<>
			<PluginSidebarMoreMenuItem target="editorial-assistant-sidebar" icon={ icon }>
				{ __( 'Editorial Assistant', 'editorial-assistant' ) }
			</PluginSidebarMoreMenuItem>
			<PluginSidebar
				name="editorial-assistant-sidebar"
				title={ __( 'Editorial Assistant', 'editorial-assistant' ) }
				icon={ icon }
			>
				<Panel>
					<HeadlinePanel />
					<LinksPanel />
					<ChatPanel />
				</Panel>
			</PluginSidebar>
		</>
	),
} );
