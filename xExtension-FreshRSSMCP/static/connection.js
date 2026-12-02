'use strict';

function setUpFreshRssMcpConnection() {
	const address = document.getElementById('mcp-endpoint');
	const copy = document.getElementById('mcp-copy');
	const check = document.getElementById('mcp-check');
	const status = document.getElementById('mcp-status');
	if (!address || !copy || !check || !status) return;

	copy.addEventListener('click', async () => {
		try {
			await navigator.clipboard.writeText(address.value);
			status.textContent = copy.dataset.done;
		} catch {
			address.focus();
			address.select();
		}
	});

	check.addEventListener('click', async () => {
		check.disabled = true;
		status.textContent = check.dataset.wait;
		const options = {credentials: 'omit', redirect: 'error', cache: 'no-store', signal: AbortSignal.timeout(10000)};
		let checking = address.value;
		try {
			const protectedResponse = await fetch(address.value, {...options, method: 'POST', headers: {
				'Content-Type': 'application/json', 'Accept': 'application/json, text/event-stream'
			}, body: JSON.stringify({jsonrpc: '2.0', id: 1, method: 'initialize', params: {
				protocolVersion: '2025-11-25', capabilities: {}, clientInfo: {name: 'FreshRSS setup check', version: '1'}
			}})});
			const challenge = protectedResponse.headers.get('WWW-Authenticate') || '';
			if (protectedResponse.status !== 401 || !challenge.includes(check.dataset.resourceMetadata)) {
				throw new Error('challenge');
			}
			checking = check.dataset.resourceMetadata;
			const resource = await (await fetch(checking, options)).json();
			if (resource.resource !== address.value || !resource.authorization_servers?.includes(check.dataset.issuer)) {
				throw new Error('resource metadata');
			}
			checking = check.dataset.discovery;
			const discovery = await (await fetch(checking, options)).json();
			if (discovery.issuer !== check.dataset.issuer || !discovery.authorization_endpoint || !discovery.token_endpoint
				|| !discovery.code_challenge_methods_supported?.includes('S256') || !discovery.client_id_metadata_document_supported) {
				throw new Error('issuer metadata');
			}
			status.textContent = check.dataset.ok;
		} catch {
			status.textContent = check.dataset.failed + ' ' + checking;
			if (checking === check.dataset.discovery) {
				status.textContent += ' ' + check.dataset.discoveryHelp;
			}
		} finally {
			check.disabled = false;
		}
	});
}

if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', setUpFreshRssMcpConnection);
else setUpFreshRssMcpConnection();
