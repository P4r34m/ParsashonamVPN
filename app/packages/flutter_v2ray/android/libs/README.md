The Android library is built from 2dust/AndroidLibXrayLite commit
`08c4a038f0948d9ba65f26d8ad407ba79ebfa056`. Apply `http-delay.patch` in
that checkout to use the HTTP delay measurement from upstream revision
`e23aca42e775ea9c31dc4e37a3472927caa3b9cf` with this binding's API and Android network-scoped sockets for probes.

To rebuild, copy the two geo data files from the bundled AAR into the checkout's
`assets/` directory. Use Go 1.24.12, Android NDK r27 and gomobile/gobind from
the x/mobile version in go.mod. From the patched checkout run:

```sh
go test -vet=off -run 'Test(DelayReusesConnection|NetworkScopedDelay)$'
gomobile bind -target=android -androidapi 21 -trimpath -ldflags='-s -w -buildid=' -o libv2ray.aar .
```
