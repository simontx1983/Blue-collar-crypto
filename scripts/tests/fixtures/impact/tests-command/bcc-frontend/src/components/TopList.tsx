// hop 2: imports the hook by a relative path; loads a module dynamically
import { useTop } from "../hooks/useTop";

export default function TopList(): null {
  void useTop();
  const name = "./lazy";
  void import(name);
  return null;
}
