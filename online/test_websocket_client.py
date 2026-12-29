import asyncio
import unittest
from unittest.mock import patch

from websockets.exceptions import WebSocketException
import websocket_client as client


class WebSocketClientTest(unittest.IsolatedAsyncioTestCase):
    async def test_redirect_is_refused_without_visiting_destination(self):
        visited = asyncio.Event()

        async def destination(reader, writer):
            visited.set()
            writer.close()
            await writer.wait_closed()

        async with await asyncio.start_server(destination, "127.0.0.1", 0) as target:
            port = target.sockets[0].getsockname()[1]

            async def redirect(reader, writer):
                try:
                    await reader.readuntil(b"\r\n\r\n")
                    writer.write(
                        f"HTTP/1.1 302 Found\r\nLocation: ws://127.0.0.1:{port}/secret\r\n"
                        "Content-Length: 0\r\nConnection: close\r\n\r\n".encode()
                    )
                    await writer.drain()
                finally:
                    writer.close()
                    await writer.wait_closed()

            async with await asyncio.start_server(redirect, "127.0.0.1", 0) as source:
                source_port = source.sockets[0].getsockname()[1]
                with self.assertRaises(WebSocketException):
                    async with client.connect_without_redirect(
                            f"ws://127.0.0.1:{source_port}/", open_timeout=2, close_timeout=1):
                        self.fail("Redirect must not connect")
                self.assertFalse(visited.is_set())

    async def test_successful_handshake_and_message(self):
        from websockets.legacy.server import serve

        async def echo(socket):
            await socket.send(await socket.recv())

        async with serve(echo, "127.0.0.1", 0) as server:
            port = server.sockets[0].getsockname()[1]
            async with client.connect_without_redirect(
                    f"ws://127.0.0.1:{port}/", open_timeout=2, close_timeout=1) as socket:
                await socket.send("test")
                self.assertEqual("test", await socket.recv())

    def test_direct_connection_uses_safe_logger_and_disables_modern_proxy(self):
        with patch.object(client, "NoRedirectConnect") as connect:
            client.connect_without_redirect("wss://example.invalid", open_timeout=10)
            args = connect.call_args.kwargs
            self.assertIs(args["logger"], client.WIRE_LOG)
            self.assertFalse(client.WIRE_LOG.propagate)
            self.assertEqual(args["open_timeout"], 10)
            if client.USE_MODERN:
                self.assertIsNone(args["proxy"])
            else:
                self.assertNotIn("proxy", args)
