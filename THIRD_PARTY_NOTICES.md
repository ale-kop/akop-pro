# Third-party notices

Dependencies installed through Composer and npm carry their own licenses in
`vendor/` and `node_modules/`. This file covers code that lives in this
repository itself.

## Baileys

`direct-connection/src/binary/tokens.js` holds the token dictionaries of WhatsApp's
binary XML, copied verbatim from Baileys (`baileys@7.0.0-rc14`, commit
`81345be`, `src/WABinary/constants.ts`). Other files under `direct-connection/src/`
were written against Baileys' reading of the protocol, and each says which
Baileys file it was read from.

```
MIT License

Copyright (c) 2026 Rajeh Taher/WhiskeySockets

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
```

## Where `wa.proto`'s field numbers come from

`direct-connection/proto/wa.proto` declares only the protobuf messages the client
reads or writes. Its field numbers are the ones WhatsApp puts on the wire: for
WhatsApp's own messages they were read from Baileys' `WAProto/WAProto.proto`
(same version as above, itself generated from WhatsApp Web), and for the Signal
envelope (`SignalMessage`, `PreKeySignalMessage`) from the published
`WhisperTextProtocol` wire format. Field numbers and names are what the protocol
requires to interoperate; the file's layout, selection and comments are ours.
