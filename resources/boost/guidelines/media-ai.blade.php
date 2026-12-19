Media AI adds an AI "Doctor image" header action to image records in the Capell
Admin media library. The action resolves the `ImageDoctor` contract, sends an
`ImageDoctorRequest` (operation + instructions), and surfaces the
`ImageDoctorResult` message as a Filament notification. Successful results may
write localized alt/caption metadata and may attach provider-returned image
bytes/base64 as a new media item on the same model and collection; never
overwrite the original image automatically. A `NullImageDoctor` is bound by
default, so the action stays hidden until a real provider is bound. Require
record-level media authorization and keep provider behavior behind the contract.
