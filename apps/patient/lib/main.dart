import 'package:material_ui/material_ui.dart';
import 'package:medova_ui/medova_ui.dart';

import 'app.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  registerMedovaLicenses();
  await prepareMedovaIcons();
  runApp(const PatientApp());
}
