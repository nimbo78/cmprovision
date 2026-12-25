"""Read-only interoperability smoke test with the official Python MCP client."""

import argparse
import asyncio
import os
import ssl
from urllib.parse import urlsplit

import httpx
from mcp import ClientSession
from mcp.client.streamable_http import streamable_http_client


async def check(origin, ca):
    url = urlsplit(origin)
    if (url.scheme != "https" or not url.hostname or url.username is not None
            or url.query or url.fragment or url.path not in ("", "/")):
        raise ValueError("Provide the station HTTPS origin only")
    headers = {"Authorization": "Bearer " + os.environ["CMPROVISION_TOKEN"]}
    async with httpx.AsyncClient(
        verify=ssl.create_default_context(cafile=ca), headers=headers,
        trust_env=False, follow_redirects=False, timeout=15,
    ) as client:
        base = origin.rstrip("/") + "/api/"
        station = (await client.get(base + "v1/station")).raise_for_status().json()
        async with streamable_http_client(base + "mcp", http_client=client) as (read, write, _):
            async with ClientSession(read, write) as session:
                hello = await session.initialize()
                assert hello.serverInfo.name == "cmprovision"
                tools = (await session.list_tools()).tools
                assert len(tools) == 8 and all(t.annotations.readOnlyHint for t in tools), "Use a read-only stand token"
                calls = 0

                async def call(name, **args):
                    nonlocal calls
                    result = await session.call_tool("cmprovision_" + name, args)
                    assert not result.isError and result.structuredContent is not None, name
                    calls += 1
                    return result.structuredContent

                status = await call("get_station")
                assert station["api_version"] == status["api_version"] == 1
                assert station["hostname"] == status["hostname"]
                usb = await call("get_usb_status")
                assert usb["mode"] in ("off", "usb_prep", "usb_eth") and isinstance(usb["boards"], list)
                for name in ("list_projects", "list_images"):
                    assert "items" in await call(name, limit=1)
                modules = await call("list_modules", limit=1)
                if modules["items"]:
                    serial = modules["items"][0]["serial"]
                    assert (await call("get_module", serial=serial))["serial"] == serial
                switches = await call("list_switches")
                if switches["items"]:
                    key = switches["items"][0]["id"]
                    assert (await call("list_ports", switch_id=key))["switch"]["id"] == key
                print(f"REST v1 + MCP {hello.protocolVersion}: {len(tools)} tools, {calls} read calls passed")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("origin")
    parser.add_argument("--ca", help="Verified public certificate or CA bundle")
    args = parser.parse_args()
    asyncio.run(check(args.origin, args.ca))
